<?php

namespace App\Http\Controllers;

use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TwoFactorAuthenticationController extends Controller
{
    /**
     * Halaman aktivasi 2FA (tujuan admin yang belum mengaktifkannya).
     */
    public function setup(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if ($user->hasTwoFactorEnabled() && ! $request->session()->has('two_factor_recovery_codes')) {
            return $user->isAdmin()
                ? redirect()->route('admin.dashboard')
                : redirect()->route('profile.edit');
        }

        return view('auth.two-factor-setup', ['user' => $user]);
    }

    /**
     * Mulai aktivasi: buat rahasia baru dan tampilkan QR. Dipanggil lagi untuk membuat QR baru.
     */
    public function enable(Request $request, TwoFactorService $twoFactor): RedirectResponse
    {
        $user = $request->user();

        if ($user->hasTwoFactorEnabled()) {
            return back()->withErrors(['code' => 'Verifikasi dua langkah sudah aktif.'], 'twoFactorConfirm');
        }

        $user->forceFill([
            'two_factor_secret' => $twoFactor->generateSecret(),
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        return back();
    }

    /**
     * Konfirmasi kode 6 digit pertama, lalu tampilkan kode pemulihan sekali saja.
     */
    public function confirm(Request $request, TwoFactorService $twoFactor): RedirectResponse
    {
        $user = $request->user();

        if (! $user->hasPendingTwoFactorSetup()) {
            return back()->withErrors(['code' => 'Mulai aktivasi dulu dengan menekan tombol Aktifkan.'], 'twoFactorConfirm');
        }

        $key = 'two-factor-confirm:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);

            throw ValidationException::withMessages([
                'code' => "Terlalu banyak percobaan. Coba lagi dalam {$seconds} detik.",
            ])->errorBag('twoFactorConfirm');
        }

        $data = $request->validateWithBag('twoFactorConfirm', [
            'code' => ['required', 'digits:6'],
        ]);

        if (! $twoFactor->verifyCode((string) $user->two_factor_secret, $data['code'])) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages([
                'code' => 'Kode salah atau sudah kedaluwarsa. Periksa kode terbaru di aplikasi authenticator.',
            ])->errorBag('twoFactorConfirm');
        }

        RateLimiter::clear($key);

        $codes = $twoFactor->generateRecoveryCodes();

        $user->forceFill([
            'two_factor_recovery_codes' => $twoFactor->hashRecoveryCodes($codes),
            'two_factor_confirmed_at' => now(),
        ])->save();

        // Disimpan di flash session: tampil sekali, hilang saat halaman dimuat ulang.
        return back()->with('two_factor_recovery_codes', $codes);
    }

    /**
     * Matikan 2FA dengan memasukkan kata sandi. Admin tidak boleh mematikannya.
     */
    public function disable(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            return back()->withErrors([
                'password' => 'Administrator wajib memakai verifikasi dua langkah, jadi tidak bisa dimatikan.',
            ], 'twoFactorDisable');
        }

        $request->validateWithBag('twoFactorDisable', [
            'password' => ['required', 'current_password'],
        ]);

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        return back()->with('status', 'two-factor-disabled');
    }
}
