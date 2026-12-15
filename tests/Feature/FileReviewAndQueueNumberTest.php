<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Konfirmasi sebelum cetak (masalah klasik #6) dan nomor antrean untuk pelanggan.
 */
class FileReviewAndQueueNumberTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('auth.admin_email_domain', 'tokoanda.com');
        config()->set('auth.admin_email', 'owner@tokoanda.com');
        config()->set('auth.admin_password', 'temporary-test-pass');

        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');

        $this->admin = User::where('email', 'owner@tokoanda.com')->firstOrFail();
        // Admin wajib 2FA, jadi admin hasil seeder diberi 2FA aktif supaya bisa membuka /admin.
        $this->admin->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
        $this->customer = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $this->travelTo(Carbon::create(2026, 12, 10, 9, 0, 0, 'Asia/Jakarta'));
    }

    public function test_order_cannot_be_processed_until_files_are_approved(): void
    {
        [$order, $item] = $this->cashOrderWithFile('print-warna');

        $this->actingAs($this->admin)
            ->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee('File belum dicek')
            ->assertSee('File OK, siap cetak')
            ->assertSee('Minta revisi');

        $this->actingAs($this->admin)
            ->patch(route('admin.orders.status', $order), ['status' => Order::STATUS_PROCESSING])
            ->assertSessionHasErrors(['status' => 'Cek file desainnya dulu. Tandai setiap file "File OK" di detail pesanan sebelum pesanan dikerjakan.']);

        $this->actingAs($this->admin)
            ->post(route('admin.orders.items.review', [$order, $item]), ['keputusan' => 'ok'])
            ->assertRedirect(route('admin.orders.show', $order));

        $item->refresh();
        $this->assertTrue($item->isFileApproved());
        $this->assertSame($this->admin->id, $item->file_reviewed_by);
        $this->assertTrue($order->fresh()->isReadyToPrint());

        $this->actingAs($this->admin)
            ->patch(route('admin.orders.status', $order), ['status' => Order::STATUS_PROCESSING])
            ->assertSessionHasNoErrors();
        $this->assertSame(Order::STATUS_PROCESSING, $order->fresh()->status);

        $this->actingAs($this->customer)
            ->get(route('orders.show', $order))
            ->assertSee('Sudah dicek toko, siap dicetak.');
    }

    public function test_revision_request_reaches_customer_and_new_upload_needs_a_new_check(): void
    {
        [$order, $item] = $this->cashOrderWithFile('print-warna');

        $this->actingAs($this->admin)
            ->post(route('admin.orders.items.review', [$order, $item]), ['keputusan' => 'revisi', 'catatan' => ''])
            ->assertSessionHasErrors('catatan');

        $this->actingAs($this->admin)
            ->post(route('admin.orders.items.review', [$order, $item]), [
                'keputusan' => 'revisi',
                'catatan' => 'Halaman 3 terpotong, kirim ulang dengan margin 1 cm.',
            ])
            ->assertSessionHas('success');

        $this->assertTrue($item->fresh()->needsFileRevision());

        $this->actingAs($this->customer)
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Toko minta revisi file ini')
            ->assertSee('Halaman 3 terpotong, kirim ulang dengan margin 1 cm.')
            ->assertSee('Kirim file revisi');

        $this->actingAs($this->customer)
            ->post(route('orders.items.upload', [$order, $item]), [
                'design_file' => UploadedFile::fake()->create('revisi.pdf', 200, 'application/pdf'),
            ])
            ->assertRedirect(route('orders.show', $order));

        $item->refresh();
        $this->assertSame('revisi.pdf', $item->design_file_name);
        $this->assertNull($item->file_review_status);
        $this->assertTrue($item->isFileAwaitingReview());

        $this->actingAs($this->admin)
            ->get(route('admin.queue.index'))
            ->assertSee('Belum dicek')
            ->assertSee('Cek file dulu');
    }

    public function test_approved_file_cannot_be_replaced_and_customers_cannot_review(): void
    {
        [$order, $item] = $this->cashOrderWithFile('print-warna');

        $this->actingAs($this->customer)
            ->post(route('admin.orders.items.review', [$order, $item]), ['keputusan' => 'ok'])
            ->assertForbidden();
        $this->assertNull($item->fresh()->file_review_status);

        $this->actingAs($this->admin)->post(route('admin.orders.items.review', [$order, $item]), ['keputusan' => 'ok']);

        $this->actingAs($this->customer)
            ->post(route('orders.items.upload', [$order, $item]), [
                'design_file' => UploadedFile::fake()->create('lain.pdf', 200, 'application/pdf'),
            ])
            ->assertSessionHas('error');

        $this->assertSame('awal.pdf', $item->fresh()->design_file_name);
        $this->assertTrue($item->fresh()->isFileApproved());
    }

    public function test_items_without_design_file_need_no_check(): void
    {
        $this->addToCart('pulpen-standar', 2);
        $this->checkout();
        $order = Order::where('user_id', $this->customer->id)->latest('id')->firstOrFail();

        $this->assertTrue($order->isReadyToPrint());
        $this->actingAs($this->admin)
            ->patch(route('admin.orders.status', $order), ['status' => Order::STATUS_READY_OR_SHIPPED])
            ->assertSessionHasNoErrors();
    }

    public function test_customer_sees_queue_number(): void
    {
        [$first] = $this->cashOrderWithFile('print-warna');

        $this->travelTo(Carbon::create(2026, 12, 10, 10, 0, 0, 'Asia/Jakarta'));
        [$second] = $this->cashOrderWithFile('fotokopi');

        // Pesanan online yang belum dibayar belum masuk antrean.
        $this->addToCart('print-hitam-putih', 1);
        $this->checkout(Order::PAYMENT_METHOD_ONLINE);
        $unpaid = Order::where('user_id', $this->customer->id)->latest('id')->firstOrFail();

        $this->actingAs($this->customer)
            ->get(route('orders.show', $first))
            ->assertSee('Ke-1 dari 2 pesanan');

        $this->actingAs($this->customer)
            ->get(route('orders.show', $second))
            ->assertSee('Ke-2 dari 2 pesanan');

        $this->actingAs($this->customer)
            ->get(route('orders.show', $unpaid))
            ->assertDontSee('Nomor antrean');

        $this->actingAs($this->customer)
            ->get(route('orders.index'))
            ->assertSee('Antrean ke-1')
            ->assertSee('Antrean ke-2');

        // Setelah pesanan pertama siap diambil, pesanan kedua naik ke nomor 1.
        $first->items()->update(['file_review_status' => OrderItem::FILE_APPROVED]);
        $this->actingAs($this->admin)->patch(route('admin.orders.status', $first), ['status' => Order::STATUS_READY_OR_SHIPPED]);

        $this->actingAs($this->customer)
            ->get(route('orders.show', $second))
            ->assertSee('Ke-1 dari 1 pesanan');
    }

    /**
     * Pesanan tunai (langsung antre) dengan satu file desain yang belum dicek.
     *
     * @return array{0: Order, 1: OrderItem}
     */
    private function cashOrderWithFile(string $slug): array
    {
        $product = Product::where('slug', $slug)->firstOrFail();

        $this->actingAs($this->customer)->post(route('cart.store'), [
            'product_id' => $product->id,
            'qty' => 2,
            'upload_mode' => 'now',
            'design_file' => UploadedFile::fake()->create('awal.pdf', 200, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->checkout();

        $order = Order::where('user_id', $this->customer->id)->latest('id')->firstOrFail();
        $this->assertSame(Order::STATUS_QUEUED, $order->status);

        return [$order, $order->items()->firstOrFail()];
    }

    private function addToCart(string $slug, int $qty): void
    {
        $this->actingAs($this->customer)->post(route('cart.store'), [
            'product_id' => Product::where('slug', $slug)->value('id'),
            'qty' => $qty,
            'upload_mode' => 'later',
        ])->assertSessionHasNoErrors();
    }

    private function checkout(string $paymentMethod = Order::PAYMENT_METHOD_CASH): void
    {
        $this->actingAs($this->customer)->post(route('checkout.store'), [
            'branch_id' => Branch::firstOrFail()->id,
            'payment_method' => $paymentMethod,
            'recipient_name' => 'Pelanggan Uji',
            'recipient_phone' => '081234567890',
        ])->assertRedirect();
    }
}
