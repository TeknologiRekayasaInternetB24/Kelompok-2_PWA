<?php

namespace App\Providers;

use App\Models\Branch;
use App\Services\CartService;
use App\Support\StorefrontCache;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View as BladeView;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Aturan kata sandi untuk daftar, reset, dan ganti kata sandi.
        Password::defaults(fn (): Password => Password::min(8)->letters()->numbers());

        RateLimiter::for('login', function (Request $request): Limit {
            return Limit::perMinute(5)->by(Str::transliterate(
                Str::lower($request->string('email')->toString()).'|'.$request->ip()
            ));
        });

        View::composer(['layouts.storefront', 'layouts.guest', 'storefront.*'], function (BladeView $view): void {
            $request = request();

            $shared = once(static function () use ($request): array {
                return [
                    'navCategories' => StorefrontCache::navCategories(),
                    'siteSettings' => StorefrontCache::siteSettings(),
                    'branches' => Branch::active()->get(),
                    'cartCount' => app(CartService::class)->itemCount($request->user()),
                ];
            });

            $view->with($shared);
        });
    }
}
