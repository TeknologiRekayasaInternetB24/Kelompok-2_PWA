<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Auth\Concerns\CompletesLogin;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CartService;
use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TwoFactorChallengeController extends Controller
{
    use CompletesLogin;

    private const MAX_ATTEMPTS = 5;

    public function create(Request $request): View|RedirectResponse
    {
        if (! $this->pendingUser($request)) {
            return redirect()->route('login');
        }

        return view('auth.two-factor-challenge');
    }

    public function store(Request $request, TwoFactorService $twoFactor, CartService $cartService): RedirectResponse
    {
        $user = $this->pendingUser($request);

        if (! $user) {
            return redirect()->route('login')
                ->withErrors(['email' => 'Sesi verifikasi sudah berakhir. Silakan masuk lagi.']);
        }

        $key = 'two-factor:'.$user->id.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);

            throw ValidationException::withMessages([
                'code' => "Terlalu banyak percobaan. Coba lagi dalam {$seconds} detik.",
            ]);
        }

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:30'],
        ]);

        $recoveryCode = trim((string) ($data['recovery_code'] ?? ''));
        $code = trim((string) ($data['code'] ?? ''));

        if ($recoveryCode === '' && $code === '') {
            throw ValidationException::withMessages([
                'code' => 'Masukkan kode verifikasi atau kode pemulihan.',
            ]);
        }

        if ($recoveryCode !== '') {
            $valid = $twoFactor->consumeRecoveryCode($user, $recoveryCode);
            $errorField = 'recovery_code';
            $errorMessage = 'Kode pemulihan tidak valid atau sudah pernah dipakai.';
        } else {
            $valid = $twoFactor->verifyCode((string) $user->two_factor_secret, $code);
            $errorField = 'code';
            $errorMessage = 'Kode verifikasi salah atau sudah kedaluwarsa. Coba lagi dengan kode terbaru.';
        }

        if (! $valid) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages([$errorField => $errorMessage]);
        }

        RateLimiter::clear($key);

        return $this->finishLogin(
            $request,
            $user,
            (bool) $request->session()->get('two_factor.remember', false),
            $cartService,
        );
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get('two_factor');

        if (! is_array($pending) || ! isset($pending['user_id'], $pending['expires_at'])) {
            return null;
        }

        if ((int) $pending['expires_at'] < now()->getTimestamp()) {
            $request->session()->forget('two_factor');

            return null;
        }

        $user = User::find($pending['user_id']);

        if (! $user || ! $user->hasTwoFactorEnabled()) {
            $request->session()->forget('two_factor');

            return null;
        }

        return $user;
    }
}
