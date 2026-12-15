<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminRoleAndAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_rejects_admin_email_domain_case_insensitively(): void
    {
        config()->set('auth.admin_email_domain', 'tokoanda.com');

        foreach (['hacker@tokoanda.com', 'Hacker@TOKOANDA.COM', 'owner@TokoAnda.com'] as $email) {
            $response = $this->post('/register', [
                'name' => 'Attacker',
                'email' => $email,
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]);

            $response->assertSessionHasErrors('email');
            $this->assertGuest();
        }
    }

    public function test_public_registration_ignores_injected_role_and_forces_customer(): void
    {
        $response = $this->post('/register', [
            'name' => 'Customer Biasa',
            'email' => 'customer.baru@gmail.com',
            'role' => User::ROLE_ADMIN,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertRedirect(route('home', absolute: false));
        $user = User::where('email', 'customer.baru@gmail.com')->firstOrFail();
        $this->assertSame(User::ROLE_CUSTOMER, $user->role);
        $this->assertFalse($user->isAdmin());
    }

    public function test_customer_cannot_update_profile_email_to_admin_domain(): void
    {
        config()->set('auth.admin_email_domain', 'tokoanda.com');
        $customer = User::factory()->create(['role' => User::ROLE_CUSTOMER]);

        $response = $this->actingAs($customer)->patch('/profile', [
            'name' => 'Customer',
            'email' => 'spoof@tokoanda.com',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertNotSame('spoof@tokoanda.com', $customer->fresh()->email);
    }

    public function test_single_login_form_redirects_admin_to_admin_dashboard_and_customer_to_home(): void
    {
        config()->set('auth.admin_email_domain', 'tokoanda.com');
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create(['role' => User::ROLE_CUSTOMER]);

        // Admin sudah punya 2FA: setelah kata sandi benar, diminta kode dulu (belum login).
        $adminResponse = $this->post('/login', [
            'email' => $admin->email,
            'password' => 'password',
        ]);
        $adminResponse->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();

        $secret = (string) $admin->two_factor_secret;
        $this->post(route('two-factor.challenge.store'), [
            'code' => app(TwoFactorService::class)->currentCode($secret),
        ])->assertRedirect(route('admin.dashboard', absolute: false));
        $this->assertAuthenticatedAs($admin);
        $this->post('/logout');

        $customerResponse = $this->post('/login', [
            'email' => $customer->email,
            'password' => 'password',
        ]);
        $customerResponse->assertRedirect(route('home', absolute: false));
    }

    public function test_admin_middleware_enforces_both_role_and_email_domain(): void
    {
        config()->set('auth.admin_email_domain', 'tokoanda.com');

        // Guest -> login
        $this->get('/admin')->assertRedirect(route('login'));

        // Customer -> 403
        $customer = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $this->actingAs($customer)->get('/admin')->assertForbidden();

        // Admin role with non-admin domain -> 403
        $wrongDomainAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'email' => 'fakeadmin@gmail.com',
        ]);
        $this->actingAs($wrongDomainAdmin)->get('/admin')->assertForbidden();

        // Customer role even with admin domain -> 403
        $customerWithAdminDomain = User::factory()->create([
            'role' => User::ROLE_CUSTOMER,
            'email' => 'staff@tokoanda.com',
        ]);
        $this->actingAs($customerWithAdminDomain)->get('/admin')->assertForbidden();

        // Valid admin (role + domain) -> 200
        $validAdmin = User::factory()->admin()->create();
        $this->actingAs($validAdmin)->get('/admin')->assertOk();
    }

    public function test_login_endpoint_is_rate_limited(): void
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', [
                'email' => $user->email,
                'password' => 'wrong-password',
            ]);
        }

        $sixth = $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $sixth->assertStatus(429);
    }
}
