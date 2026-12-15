<?php

namespace Tests\Feature;

use App\Mail\OrderReceiptMail;
use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\WorkQueueService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Cara bayar toko: tunai saat ambil, atau online. Produk yang dikerjakan mitra wajib DP 50%
 * dan baru dikerjakan setelah DP masuk.
 */
class CashAndDownPaymentTest extends TestCase
{
    use RefreshDatabase;

    private string $webhookToken = 'test-callback-token';

    private User $admin;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('auth.admin_email_domain', 'tokoanda.com');
        config()->set('auth.admin_email', 'owner@tokoanda.com');
        config()->set('auth.admin_password', 'temporary-test-pass');
        config()->set('xendit.secret_key', 'xnd_development_test');
        config()->set('xendit.webhook_token', $this->webhookToken);
        config()->set('xendit.base_url', 'https://api.xendit.co');

        $this->seed(DatabaseSeeder::class);

        $this->admin = User::where('email', 'owner@tokoanda.com')->firstOrFail();
        // Admin wajib 2FA, jadi admin hasil seeder diberi 2FA aktif supaya bisa membuka /admin.
        $this->admin->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
        $this->customer = User::factory()->create(['role' => User::ROLE_CUSTOMER]);

        $this->travelTo(Carbon::create(2026, 12, 10, 9, 0, 0, 'Asia/Jakarta'));
    }

    public function test_seeder_marks_partner_made_products(): void
    {
        $this->assertTrue(Product::where('slug', 'spanduk-flexi-china-280gr')->value('is_partner_made'));
        $this->assertTrue(Product::where('slug', 'kartu-nama-art-carton-260gr')->value('is_partner_made'));
        $this->assertFalse(Product::where('slug', 'print-warna')->value('is_partner_made'));
        $this->assertFalse(Product::where('slug', 'fotokopi')->value('is_partner_made'));
    }

    public function test_checkout_requires_payment_method_and_is_always_pickup(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Tunai saat ambil di toko')
            ->assertSee('Semua pesanan diambil di toko')
            ->assertDontSee('Diantar');

        $this->addToCart('print-warna', 10);

        $this->actingAs($this->customer)
            ->post(route('checkout.store'), $this->checkoutPayload(['payment_method' => '']))
            ->assertSessionHasErrors(['payment_method' => 'Pilih cara bayar: tunai di toko atau online.']);

        $this->actingAs($this->customer)
            ->post(route('checkout.store'), $this->checkoutPayload([
                'payment_method' => Order::PAYMENT_METHOD_CASH,
                'delivery_method' => Order::DELIVERY_SHIPPING,
                'shipping_address' => 'Jl. Contoh No. 1',
            ]))
            ->assertRedirect();

        $order = Order::sole();
        $this->assertSame(Order::DELIVERY_PICKUP, $order->delivery_method);
        $this->assertNull($order->shipping_address);
        $this->assertSame(0, $order->shipping_cost);
    }

    public function test_cash_order_without_partner_product_goes_straight_to_queue(): void
    {
        $this->addToCart('print-warna', 10);

        $this->actingAs($this->customer)
            ->post(route('checkout.store'), $this->checkoutPayload(['payment_method' => Order::PAYMENT_METHOD_CASH]));

        $order = Order::sole();
        $this->assertSame(Order::PAYMENT_METHOD_CASH, $order->payment_method);
        // File desain belum diunggah, tapi pesanan tunai sudah punya tempat di antrean.
        $this->assertSame(Order::STATUS_WAITING_FILE, $order->status);
        $this->assertSame(Order::PAYMENT_UNPAID, $order->payment_status);
        $this->assertNull($order->down_payment_amount);
        $this->assertNotNull($order->queued_at);
        $this->assertSame('2026-12-10', $order->estimatedCompletionDate()->toDateString());
        $this->assertSame('Bisa ditunggu', $order->estimatedCompletionLabel());

        $entries = app(WorkQueueService::class)->entries();
        $this->assertSame([$order->order_number], $entries->map(fn (array $e): string => $e['order']->order_number)->all());

        $this->actingAs($this->customer)
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Tunai di toko')
            ->assertSee('tunai saat mengambil pesanan di toko');

        // Belum lunas: belum dihitung sebagai omzet.
        $this->actingAs($this->admin)
            ->get(route('admin.reports.index', ['periode' => 'hari-ini']))
            ->assertViewHas('summary', fn (array $summary): bool => $summary['orders_count'] === 0);
    }

    public function test_partner_product_requires_half_down_payment_before_entering_queue(): void
    {
        $this->addToCart('spanduk-flexi-china-280gr', 1, ['length' => 2, 'width' => 1]);

        $this->actingAs($this->customer)
            ->post(route('checkout.store'), $this->checkoutPayload(['payment_method' => Order::PAYMENT_METHOD_CASH]));

        $order = Order::sole();
        $this->assertSame(Order::downPaymentFor($order->total_amount), $order->down_payment_amount);
        $this->assertSame((int) ceil($order->total_amount / 2), $order->down_payment_amount);
        $this->assertSame(Order::STATUS_WAITING_FILE, $order->status);
        $this->assertNull($order->queued_at);
        $this->assertSame('Dihitung setelah DP dibayar', $order->estimatedCompletionLabel());
        $this->assertTrue(app(WorkQueueService::class)->entries()->isEmpty());

        $this->actingAs($this->customer)
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Pesanan mulai dikerjakan setelah DP')
            ->assertSee('Bayar DP online');
    }

    public function test_admin_records_cash_down_payment_then_settlement(): void
    {
        Mail::fake();
        $order = $this->partnerOrder(Order::PAYMENT_METHOD_CASH);
        $dp = $order->down_payment_amount;
        $soldBefore = Product::where('slug', 'spanduk-flexi-china-280gr')->value('sold_count');

        // DP diterima jam 10.00 di hari yang sama.
        $this->travelTo(Carbon::create(2026, 12, 10, 10, 0, 0, 'Asia/Jakarta'));
        $this->actingAs($this->admin)
            ->from(route('admin.orders.show', $order))
            ->post(route('admin.orders.cash', $order), ['jenis' => 'dp'])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(Order::PAYMENT_PARTIAL, $order->payment_status);
        $this->assertSame($dp, $order->amount_paid);
        $this->assertSame(Order::STATUS_QUEUED, $order->status);
        $this->assertNull($order->paid_at);
        $this->assertSame('2026-12-10 10:00', $order->queuedAtLocal()->format('Y-m-d H:i'));
        // Spanduk 3 hari: dihitung dari tanggal DP masuk.
        $this->assertSame('2026-12-13', $order->estimatedCompletionDate()->toDateString());

        $payment = Payment::sole();
        $this->assertSame('cash', $payment->method);
        $this->assertSame('dp', $payment->purpose);
        $this->assertSame($dp, $payment->gross_amount);
        $this->assertSame($this->admin->id, $payment->received_by);
        Mail::assertNothingQueued();

        $this->assertSame([$order->order_number], app(WorkQueueService::class)->entries()->map(fn (array $e): string => $e['order']->order_number)->all());

        // DP tidak bisa dicatat dua kali.
        $this->actingAs($this->admin)
            ->post(route('admin.orders.cash', $order), ['jenis' => 'dp'])
            ->assertSessionHasErrors('jenis');

        // File dicek, pesanan selesai dan diambil 2 hari kemudian: pelunasan tunai.
        $order->items()->update(['file_review_status' => OrderItem::FILE_APPROVED]);
        $this->actingAs($this->admin)->patch(route('admin.orders.status', $order), ['status' => Order::STATUS_READY_OR_SHIPPED]);
        $this->travelTo(Carbon::create(2026, 12, 12, 16, 0, 0, 'Asia/Jakarta'));
        $this->actingAs($this->admin)
            ->post(route('admin.orders.cash', $order), ['jenis' => 'lunas'])
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(Order::PAYMENT_PAID, $order->payment_status);
        $this->assertSame($order->total_amount, $order->amount_paid);
        $this->assertSame(Order::STATUS_READY_OR_SHIPPED, $order->status);
        $this->assertSame('Tunai', $order->paymentTypeLabel());
        $this->assertSame('2026-12-12', $order->paid_at->timezone('Asia/Jakarta')->toDateString());
        $this->assertSame(['dp', 'remaining'], Payment::orderBy('id')->pluck('purpose')->all());
        $this->assertSame($soldBefore + 1, Product::where('slug', 'spanduk-flexi-china-280gr')->value('sold_count'));
        Mail::assertQueued(OrderReceiptMail::class, 1);

        // Omzet masuk di tanggal lunas.
        $this->actingAs($this->admin)
            ->get(route('admin.reports.index', ['periode' => 'hari-ini']))
            ->assertViewHas('summary', fn (array $summary): bool => $summary['orders_count'] === 1 && $summary['revenue'] === $order->total_amount);

        $this->actingAs($this->admin)
            ->post(route('admin.orders.cash', $order), ['jenis' => 'lunas'])
            ->assertSessionHasErrors(['jenis' => 'Pesanan ini sudah lunas.']);
    }

    public function test_online_down_payment_then_online_settlement_through_xendit(): void
    {
        Mail::fake();
        Http::fake([
            'api.xendit.co/v2/invoices' => Http::sequence()
                ->push(['id' => 'inv_dp', 'invoice_url' => 'https://checkout.xendit.co/web/inv_dp'])
                ->push(['id' => 'inv_rest', 'invoice_url' => 'https://checkout.xendit.co/web/inv_rest']),
        ]);

        $order = $this->partnerOrder(Order::PAYMENT_METHOD_ONLINE);
        $dp = $order->down_payment_amount;
        $rest = $order->total_amount - $dp;

        $this->actingAs($this->customer)->postJson(route('orders.pay', $order))->assertOk();
        Http::assertSent(fn (ClientRequest $request): bool => $request->data()['amount'] === $dp
            && collect($request->data()['items'])->sum(fn (array $item): int => $item['price'] * $item['quantity']) === $dp);

        $this->webhook(['id' => 'inv_dp', 'external_id' => $order->order_number, 'status' => 'PAID', 'amount' => $dp, 'paid_amount' => $dp])
            ->assertOk()
            ->assertJson(['status' => 'dp_paid']);

        $order->refresh();
        $this->assertSame(Order::PAYMENT_PARTIAL, $order->payment_status);
        $this->assertSame(Order::STATUS_QUEUED, $order->status);
        $this->assertNotNull($order->queued_at);
        $this->assertTrue($order->canBePaid());

        // Webhook DP terkirim ulang: tidak dihitung dua kali.
        $this->webhook(['id' => 'inv_dp', 'external_id' => $order->order_number, 'status' => 'PAID', 'amount' => $dp, 'paid_amount' => $dp])
            ->assertJson(['status' => 'already_paid']);
        $this->assertSame($dp, $order->fresh()->amount_paid);

        $this->actingAs($this->customer)->postJson(route('orders.pay', $order))->assertOk();
        Http::assertSent(fn (ClientRequest $request): bool => $request->data()['amount'] === $rest);

        $order->refresh();
        $this->webhook(['id' => 'inv_rest', 'external_id' => $order->xendit_external_id, 'status' => 'PAID', 'amount' => $rest, 'paid_amount' => $rest])
            ->assertOk()
            ->assertJson(['status' => 'paid']);

        $order->refresh();
        $this->assertSame(Order::PAYMENT_PAID, $order->payment_status);
        $this->assertSame($order->total_amount, $order->amount_paid);
        // Sudah antre sejak DP: tetap menunggu dikerjakan, tidak loncat ke Diproses.
        $this->assertSame(Order::STATUS_QUEUED, $order->status);
        Mail::assertQueued(OrderReceiptMail::class, 1);
    }

    public function test_expired_settlement_invoice_keeps_down_payment(): void
    {
        Http::fake(['api.xendit.co/v2/invoices' => Http::response(['id' => 'inv_rest', 'invoice_url' => 'https://checkout.xendit.co/web/inv_rest'])]);
        $order = $this->partnerOrder(Order::PAYMENT_METHOD_ONLINE);

        $this->actingAs($this->admin)->post(route('admin.orders.cash', $order), ['jenis' => 'dp']);
        $this->actingAs($this->customer)->postJson(route('orders.pay', $order))->assertOk();

        $order->refresh();
        $this->webhook(['id' => 'inv_rest', 'external_id' => $order->xendit_external_id, 'status' => 'EXPIRED', 'amount' => $order->remainingAmount()])
            ->assertOk();

        $order->refresh();
        $this->assertSame(Order::PAYMENT_PARTIAL, $order->payment_status);
        $this->assertSame($order->down_payment_amount, $order->amount_paid);
        $this->assertNull($order->payment_url);
        $this->assertTrue($order->canBePaid());
    }

    public function test_only_admin_can_receive_cash_and_status_change_never_marks_paid(): void
    {
        $order = $this->partnerOrder(Order::PAYMENT_METHOD_CASH);

        $this->actingAs($this->customer)
            ->post(route('admin.orders.cash', $order), ['jenis' => 'lunas'])
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->patch(route('admin.orders.status', $order), ['status' => Order::STATUS_PAID])
            ->assertSessionHasErrors('status');

        $this->actingAs($this->admin)
            ->patch(route('admin.orders.status', $order), ['status' => Order::STATUS_PROCESSING])
            ->assertRedirect();
        $this->assertSame(Order::PAYMENT_UNPAID, $order->fresh()->payment_status);

        $order->update(['status' => Order::STATUS_CANCELLED]);
        $this->actingAs($this->admin)
            ->post(route('admin.orders.cash', $order), ['jenis' => 'lunas'])
            ->assertSessionHasErrors('jenis');
        $this->assertSame(0, Payment::count());
    }

    public function test_admin_order_page_shows_cash_buttons_and_payment_history(): void
    {
        $order = $this->partnerOrder(Order::PAYMENT_METHOD_CASH);

        $this->actingAs($this->admin)
            ->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee('Terima pembayaran tunai')
            ->assertSee('Terima DP')
            ->assertSee('Terima lunas')
            ->assertSee('Data pelanggan dan pengambilan')
            ->assertDontSee('bg-whatsapp', false)
            ->assertDontSee('Pengiriman');

        $this->actingAs($this->admin)->post(route('admin.orders.cash', $order), ['jenis' => 'dp']);

        $this->actingAs($this->admin)
            ->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertDontSee('Terima DP')
            ->assertSee('Terima pelunasan')
            ->assertSee('diterima '.$this->admin->name);
    }

    public function test_online_payment_unavailable_shows_friendly_message(): void
    {
        config()->set('xendit.secret_key', '');
        $this->addToCart('print-warna', 2);
        $this->actingAs($this->customer)->post(route('checkout.store'), $this->checkoutPayload(['payment_method' => Order::PAYMENT_METHOD_ONLINE]));

        $this->actingAs($this->customer)
            ->postJson(route('orders.pay', Order::sole()))
            ->assertStatus(503)
            ->assertJson(['message' => 'Pembayaran online sedang tidak tersedia. Kamu tetap bisa bayar tunai di toko, atau tanyakan ke toko lewat WhatsApp.'])
            ->assertDontSee('XENDIT_SECRET_KEY');
    }

    public function test_atk_items_need_no_design_file_and_go_straight_to_queue(): void
    {
        $pulpen = Product::where('slug', 'pulpen-standar')->firstOrFail();
        $this->assertFalse($pulpen->requires_design_file);
        $this->assertSame(0, $pulpen->lead_time_days);

        $this->get(route('products.show', $pulpen))
            ->assertOk()
            ->assertDontSee('Panduan File Desain')
            ->assertDontSee('Upload file desain sekarang');

        $this->addToCart('pulpen-standar', 2);
        $this->actingAs($this->customer)->post(route('checkout.store'), $this->checkoutPayload());

        $order = Order::sole();
        $this->assertSame(Order::STATUS_QUEUED, $order->status);
        $this->assertNull($order->down_payment_amount);

        $this->actingAs($this->customer)
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Tidak perlu file desain.')
            ->assertDontSee('Menunggu File Desain');

        $entry = app(WorkQueueService::class)->entries()->sole();
        $this->assertSame(0, $entry['files_total']);
        $this->assertSame(0, $entry['files_missing']);
        $this->actingAs($this->admin)->get(route('admin.queue.index'))->assertSee('Tidak perlu file');
    }

    public function test_unverified_customer_can_order_and_sees_verification_reminder(): void
    {
        Notification::fake();
        $this->customer->forceFill(['email_verified_at' => null])->save();
        $this->addToCart('print-warna', 3);

        $this->actingAs($this->customer)
            ->post(route('checkout.store'), $this->checkoutPayload())
            ->assertRedirect();
        $order = Order::sole();

        $this->actingAs($this->customer)->get(route('orders.show', $order))->assertOk();
        $this->actingAs($this->customer)
            ->get(route('orders.index'))
            ->assertOk()
            ->assertSee('Email kamu belum diverifikasi')
            ->assertSee('Kirim ulang link verifikasi');

        $this->actingAs($this->customer)
            ->from(route('orders.index'))
            ->post(route('verification.send'))
            ->assertRedirect(route('orders.index'));
        Notification::assertSentTo($this->customer, VerifyEmail::class);

        $this->customer->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($this->customer)
            ->get(route('orders.index'))
            ->assertDontSee('Email kamu belum diverifikasi');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function addToCart(string $slug, int $qty, array $extra = []): void
    {
        $product = Product::where('slug', $slug)->firstOrFail();

        $this->actingAs($this->customer)->post(route('cart.store'), array_merge([
            'product_id' => $product->id,
            'qty' => $qty,
            'upload_mode' => 'later',
        ], $extra))->assertSessionHasNoErrors();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function checkoutPayload(array $overrides = []): array
    {
        return array_merge([
            'branch_id' => Branch::firstOrFail()->id,
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'recipient_name' => 'Pelanggan Uji',
            'recipient_phone' => '081234567890',
        ], $overrides);
    }

    /**
     * Pesanan spanduk (dikerjakan mitra) dengan file desain lengkap.
     */
    private function partnerOrder(string $paymentMethod): Order
    {
        $this->addToCart('spanduk-flexi-china-280gr', 1, ['length' => 2, 'width' => 1]);
        $this->actingAs($this->customer)->post(route('checkout.store'), $this->checkoutPayload(['payment_method' => $paymentMethod]));

        $order = Order::where('user_id', $this->customer->id)->latest('id')->firstOrFail();
        $order->items()->update(['design_file_path' => "design-files/orders/{$order->order_number}/file.pdf", 'design_file_name' => 'file.pdf']);
        $order->update(['status' => Order::STATUS_WAITING_PAYMENT]);

        return $order->fresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function webhook(array $payload): TestResponse
    {
        return $this->withHeaders(['x-callback-token' => $this->webhookToken])
            ->postJson(route('xendit.webhook'), $payload);
    }
}
