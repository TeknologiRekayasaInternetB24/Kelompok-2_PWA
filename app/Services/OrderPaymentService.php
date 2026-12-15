<?php

namespace App\Services;

use App\Mail\OrderReceiptMail;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Support\CacheKeys;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Satu-satunya tempat yang mencatat uang masuk ke pesanan, dari Xendit maupun tunai.
 * Panggil di dalam transaksi database dengan pesanan yang sudah dikunci (lockForUpdate).
 */
class OrderPaymentService
{
    public const METHOD_XENDIT = 'xendit';

    public const METHOD_CASH = 'cash';

    public const PURPOSE_FULL = 'full';

    public const PURPOSE_DOWN_PAYMENT = 'dp';

    public const PURPOSE_REMAINING = 'remaining';

    /**
     * @param  array<string, mixed>|null  $rawPayload
     * @return array{payment: Payment, became_paid: bool}
     */
    public function record(
        Order $order,
        int $amount,
        string $method,
        ?string $providerTransactionId = null,
        ?string $paymentType = null,
        ?array $rawPayload = null,
        ?User $receivedBy = null,
    ): array {
        $order->loadMissing(['items', 'user']);
        $now = now();
        $wasPaid = $order->isPaid();
        $purpose = $this->purposeFor($order, $amount);

        $payment = Payment::updateOrCreate(
            [
                'order_id' => $order->id,
                'provider_transaction_id' => $providerTransactionId ?? 'CASH-'.$now->format('YmdHis').'-'.Str::upper(Str::random(4)),
            ],
            [
                'method' => $method,
                'purpose' => $purpose,
                'payment_type' => $paymentType ?? ($method === self::METHOD_CASH ? 'cash' : null),
                'gross_amount' => $amount,
                'status' => Order::PAYMENT_PAID,
                'raw_payload' => $rawPayload,
                'paid_at' => $now,
                'received_by' => $receivedBy?->id,
            ],
        );

        $order->amount_paid = (int) $order->amount_paid + $amount;
        $isPaid = $order->amount_paid >= (int) $order->total_amount;

        $order->payment_status = $isPaid ? Order::PAYMENT_PAID : Order::PAYMENT_PARTIAL;
        $order->payment_type = $payment->payment_type;
        $order->payment_url = null;
        $order->payment_due_amount = null;

        if ($isPaid) {
            $order->paid_at ??= $now;
        }

        $wasQueued = $order->queued_at !== null;
        if (! $wasQueued && $order->canEnterQueue()) {
            $order->queued_at = $now;
        }

        $order->status = $this->nextStatus($order, $isPaid, $wasQueued);

        $becamePaid = ! $wasPaid && $isPaid;
        $shouldSendReceipt = $becamePaid && $order->receipt_sent_at === null && filled($order->user?->email);
        if ($shouldSendReceipt) {
            $order->receipt_sent_at = $now;
        }

        $order->save();

        CacheKeys::forgetDashboardSummary();

        if ($becamePaid) {
            // Hitung pesanan lunas per produk, dipakai untuk urutan "Sering dipesan".
            $order->items->pluck('product_id')->filter()->unique()
                ->each(fn (int $productId) => Product::whereKey($productId)->increment('sold_count'));
            CacheKeys::forgetProducts();
        }

        if ($shouldSendReceipt) {
            Mail::to($order->user->email)->queue(new OrderReceiptMail($order->fresh(['user', 'items', 'branch'])));
        }

        return ['payment' => $payment, 'became_paid' => $becamePaid];
    }

    private function purposeFor(Order $order, int $amount): string
    {
        if ((int) $order->amount_paid === 0) {
            return $amount >= (int) $order->total_amount ? self::PURPOSE_FULL : self::PURPOSE_DOWN_PAYMENT;
        }

        return self::PURPOSE_REMAINING;
    }

    private function nextStatus(Order $order, bool $isPaid, bool $wasQueued): string
    {
        // Status kerja yang sudah maju (diproses, siap, selesai, batal) tidak diubah oleh pembayaran.
        if (! in_array($order->status, [Order::STATUS_WAITING_PAYMENT, Order::STATUS_WAITING_FILE, Order::STATUS_QUEUED, Order::STATUS_PAID], true)) {
            return $order->status;
        }

        if ($order->items->contains(fn (OrderItem $item): bool => $item->isMissingDesignFile())) {
            return Order::STATUS_WAITING_FILE;
        }

        // Pesanan yang sudah antre tetap menunggu dikerjakan sampai admin memprosesnya.
        if ($wasQueued) {
            return $order->status === Order::STATUS_WAITING_FILE ? Order::STATUS_QUEUED : $order->status;
        }

        return match (true) {
            // Lunas online: Dibayar. Admin memindahkan ke Diproses setelah file dicek.
            $isPaid && ! $order->isCashPayment() => Order::STATUS_PAID,
            $order->canEnterQueue() => Order::STATUS_QUEUED,
            default => Order::STATUS_WAITING_PAYMENT,
        };
    }
}
