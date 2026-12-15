<?php

namespace App\Http\Controllers\Auth\Concerns;

use App\Models\User;
use App\Services\CartService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

trait CompletesLogin
{
    /**
     * Langkah terakhir login: baru di sini pengguna dianggap masuk.
     * Dipakai login biasa (tanpa 2FA) dan setelah kode 2FA benar.
     */
    protected function finishLogin(Request $request, User $user, bool $remember, CartService $cartService): RedirectResponse
    {
        $guestCart = (array) $request->session()->pull(CartService::SESSION_KEY, []);
        $request->session()->forget('two_factor');

        Auth::guard('web')->login($user, $remember);

        $request->session()->regenerate();

        if ($user->isAdmin()) {
            // Admin wajib 2FA: kalau belum aktif, arahkan ke halaman aktivasi dulu.
            if (! $user->hasTwoFactorEnabled()) {
                return redirect()->route('two-factor.setup');
            }

            return redirect()->intended(route('admin.dashboard', absolute: false));
        }

        if ($guestCart !== []) {
            $cartService->mergeGuestCart($user, $guestCart);
        }

        $intended = (string) $request->session()->get('url.intended', '');
        $intendedPath = (string) (parse_url($intended, PHP_URL_PATH) ?? '');
        if (Str::startsWith($intendedPath, '/admin')) {
            $request->session()->forget('url.intended');
        }

        return redirect()->intended(route('home', absolute: false));
    }
}
