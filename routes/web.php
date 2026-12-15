<?php

use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\BranchController;
use App\Http\Controllers\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ExpenseController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Admin\QueueController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\SubcategoryController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentSimulationController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TwoFactorAuthenticationController;
use App\Http\Controllers\XenditWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/katalog', [CategoryController::class, 'index'])->name('catalog.index');
Route::get('/k/{category:slug}', [CategoryController::class, 'show'])->name('categories.show');
Route::get('/p/{product:slug}', [ProductController::class, 'show'])->name('products.show');

Route::get('/cart', [CartController::class, 'index'])->name('cart.index');
Route::post('/cart', [CartController::class, 'store'])->name('cart.store');
Route::patch('/cart/{itemKey}', [CartController::class, 'update'])->name('cart.update');
Route::delete('/cart/{itemKey}', [CartController::class, 'destroy'])->name('cart.destroy');

Route::post('/xendit/webhook', [XenditWebhookController::class, 'handle'])->name('xendit.webhook');

// Verifikasi email tidak wajib untuk pesan: pelanggan toko dihubungi lewat nomor HP.
// Email tetap diverifikasi untuk reset kata sandi dan receipt (pengingat di /pesanan dan profil).
Route::middleware(['auth'])->group(function (): void {
    Route::get('/checkout', [CheckoutController::class, 'create'])->name('checkout.create');
    Route::post('/checkout', [CheckoutController::class, 'store'])->name('checkout.store');

    Route::get('/pesanan', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/pesanan/{order}', [OrderController::class, 'show'])->name('orders.show');
    Route::post('/pesanan/{order}/pay', [PaymentController::class, 'pay'])->name('orders.pay');
    Route::get('/pesanan/{order}/payment-status', [PaymentController::class, 'status'])->name('orders.payment-status');
    // Halaman bayar tiruan untuk demo; 404 kalau PAYMENT_GATEWAY bukan "simulasi" atau bukan APP_ENV local.
    Route::get('/simulasi-bayar/{order}', [PaymentSimulationController::class, 'show'])->name('payment-simulation.show');
    Route::post('/simulasi-bayar/{order}', [PaymentSimulationController::class, 'complete'])->name('payment-simulation.complete');
    Route::get('/pesanan/{order}/receipt', [PaymentController::class, 'downloadReceipt'])->name('orders.receipt');
    Route::get('/pesanan/{order}/items/{item}/file', [OrderController::class, 'downloadDesign'])->name('orders.items.download');
    Route::post('/pesanan/{order}/items/{item}/file', [OrderController::class, 'uploadDesign'])->name('orders.items.upload');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/two-factor/setup', [TwoFactorAuthenticationController::class, 'setup'])->name('two-factor.setup');
    Route::post('/two-factor', [TwoFactorAuthenticationController::class, 'enable'])->name('two-factor.enable');
    Route::post('/two-factor/confirm', [TwoFactorAuthenticationController::class, 'confirm'])->name('two-factor.confirm');
    Route::delete('/two-factor', [TwoFactorAuthenticationController::class, 'disable'])->name('two-factor.disable');
});

Route::get('/dashboard', function (Request $request) {
    return $request->user()?->isAdmin()
        ? redirect()->route('admin.dashboard')
        : redirect()->route('home');
})->middleware(['auth'])->name('dashboard');

Route::prefix('admin')->name('admin.')->middleware(['auth', 'admin'])->group(function (): void {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/antrean', [QueueController::class, 'index'])->name('queue.index');
    Route::get('/orders', [AdminOrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/{order}', [AdminOrderController::class, 'show'])->name('orders.show');
    Route::patch('/orders/{order}/status', [AdminOrderController::class, 'updateStatus'])->name('orders.status');
    Route::post('/orders/{order}/tunai', [AdminOrderController::class, 'receiveCash'])->name('orders.cash');
    Route::post('/orders/{order}/items/{item}/cek-file', [AdminOrderController::class, 'reviewFile'])->name('orders.items.review');
    Route::get('/orders/{order}/items/{item}/file', [AdminOrderController::class, 'downloadDesign'])->name('orders.items.download');
    Route::get('/laporan', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/laporan/ekspor', [ReportController::class, 'export'])->name('reports.export');
    Route::resource('pengeluaran', ExpenseController::class)
        ->except('show')
        ->parameters(['pengeluaran' => 'expense'])
        ->names('expenses');

    Route::resource('products', AdminProductController::class)->except('show');
    Route::resource('categories', AdminCategoryController::class)->except('show');
    Route::post('categories/{category}/subcategories', [SubcategoryController::class, 'store'])->name('subcategories.store');
    Route::put('subcategories/{subcategory}', [SubcategoryController::class, 'update'])->name('subcategories.update');
    Route::delete('subcategories/{subcategory}', [SubcategoryController::class, 'destroy'])->name('subcategories.destroy');

    Route::resource('banners', BannerController::class)->except('show');
    Route::resource('branches', BranchController::class)->except('show');

    Route::get('/settings', [SettingController::class, 'edit'])->name('settings.edit');
    Route::put('/settings', [SettingController::class, 'update'])->name('settings.update');
});

require __DIR__.'/auth.php';
