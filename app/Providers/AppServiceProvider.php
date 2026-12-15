<?php

namespace App\Providers;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Setting;
use App\Services\CartService;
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
            $shared = once(static function (): array {
                return [
                    'navCategories' => Category::active()
                        ->with(['subcategories' => fn ($query) => $query->active()])
                        ->get(),
                    'siteSettings' => Setting::pluck('value', 'key'),
                    'branches' => Branch::active()->get(),
                    'cartCount' => app(CartService::class)->itemCount(auth()->user()),
                ];
            });

            $view->with($shared);
        });
    }
}
