<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\CartService;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class TwoFactorLoginTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXP';

    protected function setUp(): void
    {
        parent::setUp();

        // Test tidak memakai MySQL asli atau layanan luar: cache dan session di memori.
        config()->set('cache.default', 'array');
        config()->set('session.driver', 'array');
        Cache::flush();
        RateLimiter::clear('dummy');
    }

    private function service(): TwoFactorService
    {
        return app(TwoFactorService::class);
    }

    private function loginWithPassword(User $user, bool $remember = false)
    {
        return $this->post('/login', array_filter([
            'email' => $user->email,
            'password' => 'password',
            'remember' => $remember ? '1' : null,
        ]));
    }

    private function wrongCode(): string
    {
        for ($i = 0; $i < 1000; $i++) {
            $candidate = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            if (! $this->service()->verifyCode(self::SECRET, $candidate)) {
                return $candidate;
            }
        }

        $this->fail('Tidak menemukan kode yang tidak valid.');
    }

    /**
     * @return list<string>
     */
    private function giveRecoveryCodes(User $user): array
    {
        $codes = $this->service()->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $this->service()->hashRecoveryCodes($codes)])->save();

        return $codes;
    }

    public function test_user_without_two_factor_logs_in_directly(): void
    {
        $user = User::factory()->create();

        $this->loginWithPassword($user)->assertRedirect(route('home', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    public function test_correct_password_with_two_factor_redirects_to_challenge_and_is_not_logged_in(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();

        $this->loginWithPassword($user)->assertRedirect(route('two-factor.challenge'));

        $this->assertGuest();
        $this->get(route('two-factor.challenge'))->assertOk()->assertSee('Masukkan Kode Verifikasi');
        $this->get('/pesanan')->assertRedirect(route('login'));
    }

    public function test_wrong_password_never_reaches_challenge(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'salah'])
            ->assertSessionHasErrors('email');

        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_challenge_without_pending_login_redirects_to_login(): void
    {
        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
        $this->post(route('two-factor.challenge.store'), ['code' => '123456'])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_correct_code_completes_login_and_regenerates_session(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();
        $this->loginWithPassword($user);
        $before = session()->getId();

        $this->post(route('two-factor.challenge.store'), ['code' => $this->service()->currentCode(self::SECRET)])
            ->assertRedirect(route('home', absolute: false));

        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($before, session()->getId());
        $this->assertNull(session('two_factor'));
    }

    public function test_wrong_code_is_rejected_with_clear_message(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();
        $this->loginWithPassword($user);

        $this->from(route('two-factor.challenge'))
            ->post(route('two-factor.challenge.store'), ['code' => $this->wrongCode()])
            ->assertRedirect(route('two-factor.challenge'));

        $this->assertGuest();

        $this->from(route('two-factor.challenge'))
            ->followingRedirects()
            ->post(route('two-factor.challenge.store'), ['code' => $this->wrongCode()])
            ->assertSee('Kode verifikasi salah');
    }

    public function test_empty_submission_is_rejected(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();
        $this->loginWithPassword($user);

        $this->post(route('two-factor.challenge.store'), [])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_recovery_code_works_only_once(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();
        $codes = $this->giveRecoveryCodes($user);

        $this->loginWithPassword($user);
        $this->post(route('two-factor.challenge.store'), ['recovery_code' => $codes[0]])
            ->assertRedirect(route('home', absolute: false));
        $this->assertAuthenticatedAs($user);

        // Kode terpakai dihapus dari daftar, sisa kode berkurang.
        $this->assertSame(7, $user->fresh()->remainingRecoveryCodes());

        $this->post('/logout');
        $this->loginWithPassword($user);

        $this->post(route('two-factor.challenge.store'), ['recovery_code' => $codes[0]])
            ->assertSessionHasErrors('recovery_code');
        $this->assertGuest();

        // Kode lain yang belum dipakai tetap berlaku.
        $this->post(route('two-factor.challenge.store'), ['recovery_code' => strtoupper($codes[1])])
            ->assertRedirect(route('home', absolute: false));
        $this->assertAuthenticatedAs($user);
        $this->assertSame(6, $user->fresh()->remainingRecoveryCodes());
    }

    public function test_attempts_are_limited_to_five_per_minute(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();
        $this->loginWithPassword($user);
        $wrong = $this->wrongCode();

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('two-factor.challenge.store'), ['code' => $wrong])->assertSessionHasErrors('code');
        }

        // Percobaan ke-6 ditolak walaupun kodenya benar.
        $this->from(route('two-factor.challenge'))
            ->followingRedirects()
            ->post(route('two-factor.challenge.store'), ['code' => $this->service()->currentCode(self::SECRET)])
            ->assertSee('Terlalu banyak percobaan');
        $this->assertGuest();

        // Setelah satu menit boleh mencoba lagi.
        $this->travel(61)->seconds();
        $this->post(route('two-factor.challenge.store'), ['code' => $this->service()->currentCode(self::SECRET)])
            ->assertRedirect(route('home', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    public function test_remember_me_still_works_after_two_factor(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();
        $this->loginWithPassword($user, remember: true);

        $response = $this->post(route('two-factor.challenge.store'), [
            'code' => $this->service()->currentCode(self::SECRET),
        ]);

        $names = array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies());
        $this->assertTrue(
            collect($names)->contains(fn (string $name) => str_starts_with($name, 'remember_web_')),
            'Cookie "ingat saya" harus dibuat setelah verifikasi 2FA.'
        );
    }

    public function test_pending_verification_expires_after_ten_minutes(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();
        $this->loginWithPassword($user);

        $this->travel(11)->minutes();

        $this->post(route('two-factor.challenge.store'), ['code' => $this->service()->currentCode(self::SECRET)])
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_guest_cart_is_kept_until_two_factor_is_completed(): void
    {
        $user = User::factory()->withTwoFactor(self::SECRET)->create();
        $this->withSession([CartService::SESSION_KEY => ['x' => ['dummy' => true]]]);

        $this->loginWithPassword($user);

        $this->assertTrue(session()->has(CartService::SESSION_KEY));
    }
}
