<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\FinishingOption;
use App\Models\Order;
use App\Models\PriceTier;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Subcategory;
use App\Models\User;
use App\Services\PaymentGateway;
use App\Support\CacheKeys;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class StorefrontAndDashboardCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('auth.admin_email_domain', 'tokoanda.com');
        config()->set('auth.admin_email', 'owner@tokoanda.com');
        config()->set('auth.admin_password', 'temporary-test-pass');
        $this->seed(DatabaseSeeder::class);

        Cache::flush();
    }

    public function test_storefront_pages_populate_cache_with_configured_ttls(): void
    {
        $this->assertFalse(Cache::has(CacheKeys::NAV_CATEGORIES));
        $this->assertFalse(Cache::has(CacheKeys::SITE_SETTINGS));
        $this->assertFalse(Cache::has(CacheKeys::HOME_PRODUCTS));
        $this->assertFalse(Cache::has(CacheKeys::CATALOG_PRODUCTS));

        $this->get(route('home'))->assertOk();

        $this->assertTrue(Cache::has(CacheKeys::NAV_CATEGORIES));
        $this->assertTrue(Cache::has(CacheKeys::SITE_SETTINGS));
        $this->assertTrue(Cache::has(CacheKeys::HOME_PRODUCTS));
        $this->assertFalse(Cache::has(CacheKeys::CATALOG_PRODUCTS));

        $this->get(route('catalog.index'))->assertOk();
        $this->assertTrue(Cache::has(CacheKeys::CATALOG_PRODUCTS));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->get(route('home'))->assertOk();
        $this->get(route('catalog.index'))->assertOk();

        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertFalse($queries->contains(fn (string $sql): bool => str_contains($sql, '"products"') || str_contains($sql, '`products`')));
        $this->assertFalse($queries->contains(fn (string $sql): bool => str_contains($sql, '"settings"') || str_contains($sql, '`settings`')));

        // Setelah 11 menit: cache produk (10 menit) kedaluwarsa, menu dan pengaturan (1 jam) masih ada.
        $this->travel(11)->minutes();
        $this->assertFalse(Cache::has(CacheKeys::HOME_PRODUCTS));
        $this->assertFalse(Cache::has(CacheKeys::CATALOG_PRODUCTS));
        $this->assertTrue(Cache::has(CacheKeys::NAV_CATEGORIES));
        $this->assertTrue(Cache::has(CacheKeys::SITE_SETTINGS));

        // Setelah total 61 menit: cache menu dan pengaturan (1 jam) ikut kedaluwarsa.
        $this->travel(50)->minutes();
        $this->assertFalse(Cache::has(CacheKeys::NAV_CATEGORIES));
        $this->assertFalse(Cache::has(CacheKeys::SITE_SETTINGS));
    }

    public function test_database_cache_store_works_across_requests_with_serializable_classes_disabled(): void
    {
        config()->set('cache.default', 'database');
        Cache::purge();
        DB::table('cache')->delete();

        $this->assertFalse(config('cache.serializable_classes'));

        $admin = User::factory()->admin()->create();

        // Kunjungan pertama (mengisi cache) dan kedua (membaca dari cache database).
        $this->get(route('home'))->assertOk()->assertSee('Cipta Jaya Printing');
        $this->get(route('home'))->assertOk()->assertSee('Cipta Jaya Printing');

        $this->get(route('catalog.index'))->assertOk()->assertSee('Print Hitam Putih');
        $this->get(route('catalog.index'))->assertOk()->assertSee('Print Hitam Putih');

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertSee('Order Hari Ini');
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertSee('Order Hari Ini');

        $this->assertGreaterThanOrEqual(5, DB::table('cache')->count());
    }

    public function test_admin_product_and_relation_changes_clear_cache_and_show_immediately(): void
    {
        $admin = User::factory()->admin()->create();
        $product = Product::where('slug', 'spanduk-flexi-china-280gr')->firstOrFail();

        $this->get(route('home'))->assertOk()->assertSee('Spanduk Flexi China 280gr');
        $this->get(route('catalog.index'))->assertOk()->assertSee('Spanduk Flexi China 280gr');
        $this->assertTrue(Cache::has(CacheKeys::HOME_PRODUCTS));
        $this->assertTrue(Cache::has(CacheKeys::CATALOG_PRODUCTS));

        $this->actingAs($admin)->put(route('admin.products.update', $product), [
            'name' => 'Spanduk Flexi Baru Super',
            'sku' => $product->sku,
            'category_id' => $product->category_id,
            'subcategory_id' => $product->subcategory_id,
            'pricing_type' => $product->pricing_type,
            'unit_label' => $product->unit_label,
            'base_price' => 23500,
            'min_order' => $product->min_order,
            'min_width' => $product->min_width,
            'min_length' => $product->min_length,
            'min_area' => $product->min_area,
            'lead_time_days' => $product->lead_time_days,
            'short_description' => $product->short_description,
            'description' => $product->description,
            'sort_order' => $product->sort_order,
            'is_featured' => '1',
            'is_active' => '1',
        ])->assertRedirect(route('admin.products.edit', $product));

        $this->assertFalse(Cache::has(CacheKeys::HOME_PRODUCTS));
        $this->assertFalse(Cache::has(CacheKeys::CATALOG_PRODUCTS));

        $this->get(route('home'))->assertOk()->assertSee('Spanduk Flexi Baru Super')->assertSee('Rp23.500');
        $this->get(route('catalog.index'))->assertOk()->assertSee('Spanduk Flexi Baru Super')->assertSee('Rp23.500');

        // Perubahan model relasi produk (ProductVariant, PriceTier, FinishingOption) juga menghapus cache.
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Bahan Uji Cache',
            'sku_suffix' => 'UJI',
            'price_delta' => 1000,
            'is_default' => false,
            'sort_order' => 99,
            'is_active' => true,
        ]);
        $this->assertFalse(Cache::has(CacheKeys::HOME_PRODUCTS));
        $this->get(route('catalog.index'))->assertOk();
        $this->assertTrue(Cache::has(CacheKeys::CATALOG_PRODUCTS));
        $variant->delete();
        $this->assertFalse(Cache::has(CacheKeys::CATALOG_PRODUCTS));

        $this->get(route('home'))->assertOk();
        $this->get(route('catalog.index'))->assertOk();
        $tier = PriceTier::create([
            'product_id' => $product->id,
            'min_qty' => 200,
            'max_qty' => null,
            'unit_price' => 15000,
        ]);
        $this->assertFalse(Cache::has(CacheKeys::HOME_PRODUCTS));
        $this->assertFalse(Cache::has(CacheKeys::CATALOG_PRODUCTS));
        $this->get(route('catalog.index'))->assertOk();
        $tier->delete();
        $this->assertFalse(Cache::has(CacheKeys::CATALOG_PRODUCTS));

        $this->get(route('home'))->assertOk();
        $finishing = FinishingOption::create([
            'product_id' => $product->id,
            'group_name' => 'Finishing',
            'name' => 'Lipat Pinggir Uji',
            'price_type' => 'flat',
            'price' => 2000,
            'is_default' => false,
            'sort_order' => 99,
            'is_active' => true,
        ]);
        $this->assertFalse(Cache::has(CacheKeys::HOME_PRODUCTS));
        $this->get(route('home'))->assertOk();
        $finishing->delete();
        $this->assertFalse(Cache::has(CacheKeys::HOME_PRODUCTS));

        // Hapus produk dari admin langsung menghapus cache dan menghilangkan produk dari katalog.
        $this->get(route('catalog.index'))->assertOk();
        $this->actingAs($admin)->delete(route('admin.products.destroy', $product))
            ->assertRedirect(route('admin.products.index'));
        $this->actingAs($admin)->get(route('admin.products.index'))->assertOk();

        $this->assertFalse(Cache::has(CacheKeys::HOME_PRODUCTS));
        $this->assertFalse(Cache::has(CacheKeys::CATALOG_PRODUCTS));
        $this->get(route('catalog.index'))->assertOk()->assertDontSee('Spanduk Flexi Baru Super');
    }

    public function test_admin_category_and_subcategory_changes_clear_nav_and_product_caches_immediately(): void
    {
        $admin = User::factory()->admin()->create();

        $this->get(route('home'))->assertOk();
        $this->get(route('catalog.index'))->assertOk();
        $this->assertTrue(Cache::has(CacheKeys::NAV_CATEGORIES));
        $this->assertTrue(Cache::has(CacheKeys::HOME_PRODUCTS));
        $this->assertTrue(Cache::has(CacheKeys::CATALOG_PRODUCTS));

        $this->actingAs($admin)->post(route('admin.categories.store'), [
            'name' => 'Merchandise Promosi',
            'icon' => 'gift',
            'sort_order' => 9,
            'is_active' => '1',
        ])->assertRedirect();

        $this->assertFalse(Cache::has(CacheKeys::NAV_CATEGORIES));
        $this->assertFalse(Cache::has(CacheKeys::HOME_PRODUCTS));
        $this->assertFalse(Cache::has(CacheKeys::CATALOG_PRODUCTS));

        $category = Category::where('name', 'Merchandise Promosi')->firstOrFail();
        $this->get(route('home'))->assertOk()->assertSee('Merchandise Promosi');

        $this->actingAs($admin)->put(route('admin.categories.update', $category), [
            'name' => 'Merchandise & Souvenir',
            'icon' => 'gift',
            'sort_order' => 9,
            'is_active' => '1',
        ])->assertRedirect(route('admin.categories.edit', $category));

        $this->assertFalse(Cache::has(CacheKeys::NAV_CATEGORIES));
        $category->refresh();
        $this->get(route('home'))->assertOk()->assertSee('Merchandise &amp; Souvenir', false);

        $this->actingAs($admin)->post(route('admin.subcategories.store', $category), [
            'name' => 'Mug Custom',
            'sort_order' => 1,
            'is_active' => '1',
        ])->assertRedirect(route('admin.categories.edit', $category));

        $this->assertFalse(Cache::has(CacheKeys::NAV_CATEGORIES));
        $this->get(route('categories.show', $category->slug))->assertOk()->assertSee('Mug Custom');

        $subcategory = Subcategory::where('name', 'Mug Custom')->firstOrFail();
        $this->actingAs($admin)->put(route('admin.subcategories.update', $subcategory), [
            'name' => 'Mug Keramik Custom',
            'sort_order' => 1,
            'is_active' => '1',
        ])->assertRedirect(route('admin.categories.edit', $category));

        $this->assertFalse(Cache::has(CacheKeys::NAV_CATEGORIES));
        $this->get(route('categories.show', $category->slug))->assertOk()->assertSee('Mug Keramik Custom');

        $this->actingAs($admin)->delete(route('admin.subcategories.destroy', $subcategory))
            ->assertRedirect(route('admin.categories.edit', $category));
        $this->assertFalse(Cache::has(CacheKeys::NAV_CATEGORIES));
    }

    public function test_admin_store_settings_update_clears_cache_and_updates_storefront_immediately(): void
    {
        $admin = User::factory()->admin()->create();

        $this->get(route('home'))->assertOk()->assertSee('Cipta Jaya Printing');
        $this->assertTrue(Cache::has(CacheKeys::SITE_SETTINGS));

        $this->actingAs($admin)->put(route('admin.settings.update'), [
            'site_name' => 'Cipta Jaya Print Baru',
            'tagline' => 'Cepat, Rapi, Terjangkau',
            'announcement' => 'Diskon cetak spanduk minggu ini',
            'store_address' => 'Pekarungan, Sukodono, Sidoarjo',
            'operational_hours' => 'Setiap hari, 06.30-22.30 WIB',
            'support_phone' => '0896-9998-2010',
            'support_email' => 'halo@tokoanda.com',
            'footer_about' => 'Percetakan digital di Sukodono.',
            'payment_methods' => 'Tunai, QRIS',
            'shipping_couriers' => 'Ambil di toko',
        ])->assertRedirect(route('admin.settings.edit'));

        $this->assertFalse(Cache::has(CacheKeys::SITE_SETTINGS));

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Cipta Jaya Print Baru')
            ->assertSee('Diskon cetak spanduk minggu ini')
            ->assertSee('Setiap hari, 06.30-22.30 WIB');
    }

    public function test_dashboard_summary_caches_for_five_minutes_and_clears_when_payment_arrives(): void
    {
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $branch = Branch::firstOrFail();

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas('ordersTodayCount', 0)
            ->assertViewHas('revenueToday', 0)
            ->assertViewHas('revenueMonth', 0);

        $this->assertTrue(Cache::has(CacheKeys::ADMIN_DASHBOARD_SUMMARY));

        // Pesanan tunai baru belum dibayar: daftar terbaru tampil langsung, angka ringkasan tetap di cache.
        $cashOrder = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'PS-CACHE-TUNAI-01',
            'status' => Order::STATUS_QUEUED,
            'delivery_method' => Order::DELIVERY_PICKUP,
            'branch_id' => $branch->id,
            'branch_snapshot' => $branch->name,
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'recipient_name' => 'Ani Pembeli',
            'recipient_phone' => '081234567890',
            'subtotal_amount' => 75000,
            'shipping_cost' => 0,
            'total_amount' => 75000,
            'payment_status' => Order::PAYMENT_UNPAID,
        ]);

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('PS-CACHE-TUNAI-01')
            ->assertViewHas('ordersTodayCount', 0);

        // Setelah 6 menit, ringkasan kedaluwarsa dan terhitung ulang.
        $this->travel(6)->minutes();
        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas('ordersTodayCount', 1)
            ->assertViewHas('revenueToday', 0);

        $this->assertTrue(Cache::has(CacheKeys::ADMIN_DASHBOARD_SUMMARY));

        // Pembayaran tunai masuk: cache ringkasan langsung terhapus dan pendapatan langsung naik.
        $this->actingAs($admin)->post(route('admin.orders.cash', $cashOrder), [
            'jenis' => 'lunas',
        ])->assertRedirect();

        $this->assertFalse(Cache::has(CacheKeys::ADMIN_DASHBOARD_SUMMARY));

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas('revenueToday', 75000)
            ->assertViewHas('revenueMonth', 75000);

        $this->assertTrue(Cache::has(CacheKeys::ADMIN_DASHBOARD_SUMMARY));

        // Pembayaran online (simulasi) masuk: cache ringkasan juga langsung terhapus.
        config()->set('payment.gateway', PaymentGateway::SIMULATION);
        config()->set('app.env', 'local');
        Mail::fake();

        $onlineOrder = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'PS-CACHE-ONLINE-02',
            'status' => Order::STATUS_WAITING_PAYMENT,
            'delivery_method' => Order::DELIVERY_PICKUP,
            'branch_id' => $branch->id,
            'branch_snapshot' => $branch->name,
            'payment_method' => Order::PAYMENT_METHOD_ONLINE,
            'recipient_name' => 'Budi Online',
            'recipient_phone' => '081299998888',
            'subtotal_amount' => 25000,
            'shipping_cost' => 0,
            'total_amount' => 25000,
            'payment_status' => Order::PAYMENT_UNPAID,
        ]);

        $this->actingAs($customer)->postJson(route('orders.pay', $onlineOrder))->assertOk();
        $this->actingAs($customer)->post(route('payment-simulation.complete', $onlineOrder), [
            'hasil' => 'berhasil',
        ])->assertRedirect(route('orders.show', $onlineOrder));

        $this->assertFalse(Cache::has(CacheKeys::ADMIN_DASHBOARD_SUMMARY));

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas('revenueToday', 100000)
            ->assertViewHas('revenueMonth', 100000);
    }

    public function test_cart_orders_queue_reports_and_customer_pages_are_never_cached(): void
    {
        config()->set('cache.default', 'database');
        Cache::purge();
        DB::table('cache')->delete();

        $admin = User::factory()->admin()->create();
        $customerA = User::factory()->create(['role' => User::ROLE_CUSTOMER, 'name' => 'Pelanggan Satu']);
        $customerB = User::factory()->create(['role' => User::ROLE_CUSTOMER, 'name' => 'Pelanggan Dua']);
        $product = Product::where('requires_design_file', false)->firstOrFail();
        $branch = Branch::firstOrFail();

        $this->actingAs($customerA)->post(route('cart.store'), [
            'product_id' => $product->id,
            'qty' => 10,
            'upload_mode' => 'later',
        ])->assertRedirect(route('cart.index'));

        $this->actingAs($customerA)->get(route('cart.index'))
            ->assertOk()
            ->assertSee($product->name);

        // Keranjang tidak pernah tercampur antar pelanggan.
        $this->actingAs($customerB)->get(route('cart.index'))
            ->assertOk()
            ->assertSee('Keranjang belanja masih kosong');

        // Pelanggan A checkout dan melihat pesanan miliknya.
        $this->actingAs($customerA)->get(route('checkout.create'))->assertOk();
        $this->actingAs($customerA)->post(route('checkout.store'), [
            'branch_id' => $branch->id,
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'recipient_name' => 'Pelanggan Satu',
            'recipient_phone' => '081211112222',
        ])->assertRedirect();

        $order = Order::where('user_id', $customerA->id)->latest('id')->firstOrFail();

        $this->actingAs($customerA)->get(route('orders.index'))->assertOk()->assertSee($order->order_number);
        $this->actingAs($customerA)->get(route('orders.show', $order))->assertOk()->assertSee($order->order_number);
        $this->actingAs($customerA)->get(route('profile.edit'))->assertOk()->assertSee('Pelanggan Satu');

        // Pelanggan B tidak melihat pesanan Pelanggan A.
        $this->actingAs($customerB)->get(route('orders.index'))->assertOk()->assertDontSee($order->order_number);

        // Antrean kerja dan laporan tidak di-cache; perubahan status langsung terlihat ke pelanggan.
        $this->actingAs($admin)->get(route('admin.queue.index'))->assertOk()->assertSee($order->order_number);
        $this->actingAs($admin)->get(route('admin.orders.index'))->assertOk()->assertSee($order->order_number);
        $this->actingAs($admin)->get(route('admin.reports.index'))->assertOk();

        $this->actingAs($admin)->patch(route('admin.orders.status', $order), [
            'status' => Order::STATUS_READY_OR_SHIPPED,
        ])->assertRedirect(route('admin.orders.show', $order));

        $this->actingAs($customerA)->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Siap Diambil');

        $allowedKeys = [
            CacheKeys::NAV_CATEGORIES,
            CacheKeys::SITE_SETTINGS,
            CacheKeys::HOME_PRODUCTS,
            CacheKeys::CATALOG_PRODUCTS,
            CacheKeys::ADMIN_DASHBOARD_SUMMARY,
        ];

        $storedKeys = DB::table('cache')->pluck('key');
        foreach ($storedKeys as $storedKey) {
            $matchesAllowed = collect($allowedKeys)->contains(
                static fn (string $allowed): bool => str_ends_with((string) $storedKey, $allowed),
            );
            $this->assertTrue($matchesAllowed, "Unexpected cache key stored: {$storedKey}");
        }
    }
}
