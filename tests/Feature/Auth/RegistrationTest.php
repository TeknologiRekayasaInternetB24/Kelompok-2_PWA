<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_can_register_and_continue_without_verifying_first(): void
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'customer@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $this->assertAuthenticated();
        $user = User::where('email', 'customer@example.com')->firstOrFail();
        $this->assertSame(User::ROLE_CUSTOMER, $user->role);
        $this->assertNull($user->email_verified_at);
        $response->assertRedirect(route('home', absolute: false));
        $response->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'Link verifikasi sudah dikirim ke customer@example.com'));
    }

    public function test_registration_errors_are_shown_in_indonesian(): void
    {
        User::factory()->create(['email' => 'sudah@example.com']);

        $this->from('/register')
            ->followingRedirects()
            ->post('/register', [
                'name' => '',
                'email' => 'sudah@example.com',
                'password' => 'abc',
                'password_confirmation' => 'xyz',
            ])
            ->assertOk()
            ->assertSee('Email ini sudah terdaftar.')
            ->assertSee('Nama wajib diisi.')
            ->assertSee('Konfirmasi kata sandi tidak sama.')
            ->assertDontSee('validation.');
    }
}
