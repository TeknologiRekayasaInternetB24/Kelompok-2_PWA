<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordRulesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function weakPasswords(): array
    {
        return [
            'terlalu pendek' => ['abc12'],
            'hanya huruf' => ['hurufsaja'],
            'hanya angka' => ['1234567890'],
        ];
    }

    #[DataProvider('weakPasswords')]
    public function test_registration_rejects_weak_passwords(string $password): void
    {
        $this->post('/register', [
            'name' => 'Pelanggan Baru',
            'email' => 'baru@example.com',
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertSessionHasErrors('password');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'baru@example.com']);
    }

    public function test_registration_accepts_password_with_letters_and_numbers(): void
    {
        $this->post('/register', [
            'name' => 'Pelanggan Baru',
            'email' => 'baru@example.com',
            'password' => 'kopi2026',
            'password_confirmation' => 'kopi2026',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => 'baru@example.com']);
    }

    #[DataProvider('weakPasswords')]
    public function test_password_update_rejects_weak_passwords(string $password): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('/profile')
            ->put('/password', [
                'current_password' => 'password',
                'password' => $password,
                'password_confirmation' => $password,
            ])
            ->assertSessionHasErrorsIn('updatePassword', 'password');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    #[DataProvider('weakPasswords')]
    public function test_password_reset_rejects_weak_passwords(string $password): void
    {
        $user = User::factory()->create();
        $token = Password::createToken($user);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_password_rule_hint_is_shown_on_register_reset_and_profile_forms(): void
    {
        $user = User::factory()->create();
        $hint = 'Minimal 8 karakter dan harus mengandung huruf serta angka.';

        $this->get('/register')->assertSee($hint);
        $this->get('/reset-password/token-apa-saja?email=a@b.com')->assertSee($hint);
        $this->actingAs($user)->get('/profile')->assertSee($hint);
    }
}
