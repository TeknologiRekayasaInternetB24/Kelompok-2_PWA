<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\PdfPageCounter;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Print dokumen per lembar: jumlah halaman PDF dihitung server dan ditampilkan ke admin
 * supaya jumlah lembar yang dipesan bisa dicocokkan dengan filenya (masalah klasik #2).
 */
class PdfPageCountTest extends TestCase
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
    }

    public function test_counter_reads_pages_and_returns_null_for_files_it_cannot_read(): void
    {
        $counter = app(PdfPageCounter::class);

        $this->assertSame(3, $counter->countUploadedFile($this->pdfWithPages(3)));
        $this->assertSame(1, $counter->countUploadedFile($this->pdfWithPages(1)));

        $broken = UploadedFile::fake()->createWithContent('rusak.pdf', '%PDF-1.4 bukan pdf utuh');
        $this->assertNull($counter->countUploadedFile($broken));

        $image = UploadedFile::fake()->image('foto.jpg');
        $this->assertNull($counter->countUploadedFile($image));
    }

    public function test_print_products_are_flagged_and_show_page_counting_on_product_page(): void
    {
        $this->assertTrue(Product::where('slug', 'print-warna')->value('counts_pdf_pages'));
        $this->assertTrue(Product::where('slug', 'print-hitam-putih')->value('counts_pdf_pages'));
        $this->assertFalse(Product::where('slug', 'fotokopi')->value('counts_pdf_pages'));

        $this->get(route('products.show', 'print-warna'))
            ->assertOk()
            ->assertSee('Halaman PDF langsung dihitung jadi jumlah lembar.')
            ->assertSee('Rangkap (salinan)')
            ->assertSee('Jumlah lembar');

        $this->get(route('products.show', 'spanduk-flexi-china-280gr'))
            ->assertOk()
            ->assertDontSee('Rangkap (salinan)')
            ->assertDontSee('Halaman PDF langsung dihitung jadi jumlah lembar.');
    }

    public function test_page_count_travels_from_cart_to_order_and_admin_sees_copies(): void
    {
        $this->addPrintToCart(qty: 6, pages: 3);

        $cartItem = CartItem::whereHas('cart', fn ($q) => $q->where('user_id', $this->customer->id))->firstOrFail();
        $this->assertSame(3, $cartItem->design_page_count);

        $this->actingAs($this->customer)->get(route('cart.index'))
            ->assertOk()
            ->assertSee('PDF 3 halaman');

        $item = $this->checkoutAndGetItem();
        $this->assertSame(3, $item->design_page_count);

        $this->actingAs($this->admin)->get(route('admin.orders.show', $item->order))
            ->assertOk()
            ->assertSee('PDF 3 halaman, dipesan 6 lembar (2 rangkap)')
            ->assertDontSee('Jumlah lembar bukan kelipatan jumlah halaman.');

        $this->actingAs($this->customer)->get(route('orders.show', $item->order))
            ->assertOk()
            ->assertSee('PDF 3 halaman, dipesan 6 lembar (2 rangkap)');
    }

    public function test_admin_is_warned_when_sheet_count_is_not_a_multiple_of_pages(): void
    {
        $this->addPrintToCart(qty: 5, pages: 3, notes: 'Cetak halaman 1 dan 2 saja');
        $item = $this->checkoutAndGetItem();

        $this->assertTrue($item->pdfPagesMismatch());

        $this->actingAs($this->admin)->get(route('admin.orders.show', $item->order))
            ->assertOk()
            ->assertSee('PDF 3 halaman, dipesan 5 lembar')
            ->assertSee('Jumlah lembar bukan kelipatan jumlah halaman. Baca catatan pelanggan sebelum cetak.');
    }

    public function test_file_uploaded_after_checkout_is_counted_too(): void
    {
        $this->actingAs($this->customer)->post(route('cart.store'), [
            'product_id' => Product::where('slug', 'print-hitam-putih')->value('id'),
            'qty' => 4,
            'upload_mode' => 'later',
        ])->assertSessionHasNoErrors();

        $item = $this->checkoutAndGetItem();
        $this->assertNull($item->design_page_count);

        $this->actingAs($this->customer)
            ->post(route('orders.items.upload', [$item->order, $item]), [
                'design_file' => $this->pdfWithPages(4),
            ])
            ->assertRedirect();

        $this->assertSame(4, $item->fresh()->design_page_count);
    }

    public function test_other_products_only_show_page_count_without_sheet_comparison(): void
    {
        $sticker = Product::where('slug', 'stiker-a3-bontak-vinyl-transparan')->firstOrFail();
        $this->assertFalse($sticker->counts_pdf_pages);

        $this->actingAs($this->customer)->post(route('cart.store'), [
            'product_id' => $sticker->id,
            'qty' => 10,
            'upload_mode' => 'now',
            'design_file' => $this->pdfWithPages(2),
        ])->assertSessionHasNoErrors();

        $item = $this->checkoutAndGetItem();

        $this->assertSame('PDF 2 halaman', $item->pdfPageSummary());
        $this->assertFalse($item->pdfPagesMismatch());
    }

    public function test_admin_can_toggle_page_counting_on_a_product(): void
    {
        $product = Product::where('slug', 'fotokopi')->firstOrFail();

        $this->actingAs($this->admin)->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertSee('Jumlah lembar dihitung dari halaman PDF');

        $payload = [
            'category_id' => $product->category_id,
            'subcategory_id' => $product->subcategory_id,
            'name' => $product->name,
            'slug' => $product->slug,
            'sku' => $product->sku,
            'pricing_type' => $product->pricing_type,
            'unit_label' => $product->unit_label,
            'base_price' => $product->base_price,
            'min_order' => $product->min_order,
            'lead_time_days' => $product->lead_time_days,
            'sort_order' => $product->sort_order,
            'description' => $product->description,
            'is_active' => 1,
            'requires_design_file' => 1,
            'counts_pdf_pages' => 1,
            'variants' => [['id' => '', 'name' => 'Standar', 'sku_suffix' => 'STD', 'price_delta' => 0, 'is_default' => 1, 'is_active' => 1]],
            'price_tiers' => [['min_qty' => 1, 'max_qty' => null, 'unit_price' => $product->base_price]],
        ];

        $this->actingAs($this->admin)->put(route('admin.products.update', $product), $payload)
            ->assertSessionHasNoErrors();

        $this->assertTrue($product->fresh()->counts_pdf_pages);
    }

    private function pdfWithPages(int $pages, string $name = 'tugas.pdf'): UploadedFile
    {
        $html = collect(range(1, $pages))
            ->map(fn (int $page): string => '<div style="page-break-after: '.($page < $pages ? 'always' : 'auto').'">Halaman '.$page.'</div>')
            ->implode('');

        return UploadedFile::fake()->createWithContent($name, Pdf::loadHTML($html)->output());
    }

    private function addPrintToCart(int $qty, int $pages, ?string $notes = null): void
    {
        $this->actingAs($this->customer)->post(route('cart.store'), [
            'product_id' => Product::where('slug', 'print-warna')->value('id'),
            'qty' => $qty,
            'upload_mode' => 'now',
            'design_file' => $this->pdfWithPages($pages),
            'notes' => $notes,
        ])->assertSessionHasNoErrors();
    }

    private function checkoutAndGetItem(): OrderItem
    {
        $this->actingAs($this->customer)->post(route('checkout.store'), [
            'branch_id' => Branch::firstOrFail()->id,
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'recipient_name' => 'Pelanggan Uji',
            'recipient_phone' => '081234567890',
        ])->assertRedirect();

        return Order::where('user_id', $this->customer->id)->latest('id')->firstOrFail()->items()->firstOrFail();
    }
}
