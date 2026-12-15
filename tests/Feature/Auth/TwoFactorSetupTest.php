<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TwoFactorSetupTest extends TestCase
{
    use RefreshDatabase;

    private function service(): TwoFactorService
    {
        return app(TwoFactorService::class);
    }

    public function test_profile_shows_two_factor_section_with_enable_button(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/profile')
            ->assertOk()
            ->assertSee('Verifikasi dua langkah')
            ->assertSee('Aktifkan verifikasi dua langkah');
    }

    public function test_enabling_shows_qr_code_and_manual_key_and_stores_secret_encrypted(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('two-factor.enable'))->assertRedirect();

        $user->refresh();
        $this->assertTrue($user->hasPendingTwoFactorSetup());
        $this->assertFalse($user->hasTwoFactorEnabled());

        $stored = DB::table('users')->where('id', $user->id)->value('two_factor_secret');
        $this->assertNotSame($user->two_factor_secret, $stored, 'Rahasia 2FA harus tersimpan terenkripsi.');

        $this->actingAs($user)->get('/profile')
            ->assertOk()
            ->assertSee('<svg', false)
            ->assertSee(implode(' ', str_split($user->two_factor_secret, 4)));
    }

    public function test_wrong_code_does_not_activate_two_factor(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('two-factor.enable'));

        $this->actingAs($user)->from('/profile')
            ->post(route('two-factor.confirm'), ['code' => '12345'])
            ->assertSessionHasErrorsIn('twoFactorConfirm', 'code');

        $secret = (string) $user->fresh()->two_factor_secret;
        $wrong = $this->codeThatIsNotValid($secret);

        $this->actingAs($user)->from('/profile')
            ->post(route('two-factor.confirm'), ['code' => $wrong])
            ->assertSessionHasErrorsIn('twoFactorConfirm', 'code');

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_correct_code_activates_and_shows_eight_recovery_codes_only_once(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('two-factor.enable'));
        $secret = (string) $user->fresh()->two_factor_secret;

        $response = $this->actingAs($user)->from('/profile')
            ->post(route('two-factor.confirm'), ['code' => $this->service()->currentCode($secret)]);

        $response->assertSessionHasNoErrors()->assertRedirect('/profile');
        $codes = session('two_factor_recovery_codes');
        $this->assertCount(8, $codes);

        $user->refresh();
        $this->assertTrue($user->hasTwoFactorEnabled());
        $this->assertSame(8, $user->remainingRecoveryCodes());

        // Yang tersimpan hanya hash, bukan kode aslinya.
        $raw = (string) DB::table('users')->where('id', $user->id)->value('two_factor_recovery_codes');
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $raw);
        }

        // Muncul sekali di halaman setelah konfirmasi...
        $first = $this->actingAs($user)->withSession(['two_factor_recovery_codes' => $codes])->get('/profile');
        $first->assertSee($codes[0]);

        // ...dan tidak muncul lagi saat dimuat ulang. Profil hanya menampilkan jumlah sisa.
        $this->actingAs($user)->get('/profile')
            ->assertDontSee($codes[0])
            ->assertSee('Sisa kode pemulihan: 8 dari 8');
    }

    public function test_cannot_confirm_without_starting_setup(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->from('/profile')
            ->post(route('two-factor.confirm'), ['code' => '123456'])
            ->assertSessionHasErrorsIn('twoFactorConfirm', 'code');

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_disabling_requires_the_correct_password(): void
    {
        $user = User::factory()->withTwoFactor()->create();

        $this->actingAs($user)->from('/profile')
            ->delete(route('two-factor.disable'), ['password' => 'salah-total'])
            ->assertSessionHasErrorsIn('twoFactorDisable', 'password');
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());

        $this->actingAs($user)->from('/profile')
            ->delete(route('two-factor.disable'), ['password' => 'password'])
            ->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertFalse($user->hasTwoFactorEnabled());
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_recovery_codes);
    }

    public function test_admin_cannot_disable_two_factor(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->from('/profile')
            ->delete(route('two-factor.disable'), ['password' => 'password'])
            ->assertSessionHasErrorsIn('twoFactorDisable', 'password');

        $this->assertTrue($admin->fresh()->hasTwoFactorEnabled());
    }

    public function test_confirm_attempts_are_rate_limited(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('two-factor.enable'));
        $secret = (string) $user->fresh()->two_factor_secret;
        $wrong = $this->codeThatIsNotValid($secret);

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)->post(route('two-factor.confirm'), ['code' => $wrong]);
        }

        $this->actingAs($user)->from('/profile')
            ->post(route('two-factor.confirm'), ['code' => $this->service()->currentCode($secret)])
            ->assertSessionHasErrorsIn('twoFactorConfirm', 'code');

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_guest_cannot_use_two_factor_endpoints(): void
    {
        $this->post(route('two-factor.enable'))->assertRedirect(route('login'));
        $this->post(route('two-factor.confirm'), ['code' => '123456'])->assertRedirect(route('login'));
        $this->get(route('two-factor.setup'))->assertRedirect(route('login'));
    }

    private function codeThatIsNotValid(string $secret): string
    {
        $service = $this->service();

        for ($i = 0; $i < 1000; $i++) {
            $candidate = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            if (! $service->verifyCode($secret, $candidate)) {
                return $candidate;
            }
        }

        $this->fail('Tidak menemukan kode yang tidak valid.');
    }
}
