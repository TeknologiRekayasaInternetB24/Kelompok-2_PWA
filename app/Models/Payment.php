<?php

namespace App\Models;

use App\Support\CacheKeys;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $fillable = [
        'order_id',
        'method',
        'purpose',
        'received_by',
        'provider_transaction_id',
        'payment_type',
        'gross_amount',
        'status',
        'raw_payload',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'gross_amount' => 'integer',
            'raw_payload' => 'array',
            'paid_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static function (self $payment): void {
            if ($payment->status === Order::PAYMENT_PAID || $payment->wasChanged('status')) {
                CacheKeys::forgetDashboardSummary();
            }
        });

        static::deleted(static fn () => CacheKeys::forgetDashboardSummary());
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function purposeLabel(): string
    {
        return match ($this->purpose) {
            'dp' => 'DP',
            'remaining' => 'Pelunasan',
            default => 'Lunas',
        };
    }

    public function statusLabel(): string
    {
        return Order::paymentStatusLabels()[$this->status] ?? ucfirst($this->status);
    }

    public function paymentTypeLabel(): string
    {
        return Order::formatPaymentType($this->payment_type);
    }
}
