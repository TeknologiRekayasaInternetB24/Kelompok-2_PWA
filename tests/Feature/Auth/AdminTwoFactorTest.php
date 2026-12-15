<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('auth.admin_email_domain', 'tokoanda.com');
    }

    public function test_admin_without_two_factor_is_redirected_to_activation_after_login(): void
    {
        $admin = User::factory()->admin()->withoutTwoFactor()->create();

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.setup'));

        // Sudah login (belum punya 2FA yang bisa ditanyakan), tapi belum bisa buka /admin.
        $this->assertAuthenticatedAs($admin);
        $this->get('/admin')->assertRedirect(route('two-factor.setup'));
    }

    public function test_admin_without_two_factor_cannot_open_any_admin_page(): void
    {
        $admin = User::factory()->admin()->withoutTwoFactor()->create();

        foreach (['/admin', '/admin/orders', '/admin/products', '/admin/settings'] as $path) {
            $this->actingAs($admin)->get($path)->assertRedirect(route('two-factor.setup'));
        }
    }

    public function test_activation_page_explains_requirement_and_works_for_admin(): void
    {
        $admin = User::factory()->admin()->withoutTwoFactor()->create();

        $this->actingAs($admin)->get(route('two-factor.setup'))
            ->assertOk()
            ->assertSee('Sebelum membuka panel admin')
            ->assertSee('Aktifkan verifikasi dua langkah');
    }

    public function test_admin_can_activate_two_factor_and_then_open_admin_panel(): void
    {
        $admin = User::factory()->admin()->withoutTwoFactor()->create();
        $service = app(TwoFactorService::class);

        $this->actingAs($admin)->post(route('two-factor.enable'));
        $secret = (string) $admin->fresh()->two_factor_secret;

        $this->actingAs($admin)->from(route('two-factor.setup'))
            ->post(route('two-factor.confirm'), ['code' => $service->currentCode($secret)])
            ->assertRedirect(route('two-factor.setup'));

        $this->actingAs($admin)->get('/admin')->assertOk();
    }

    public function test_admin_with_two_factor_opens_admin_panel_and_setup_page_redirects_away(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/admin')->assertOk();
        $this->actingAs($admin)->get(route('two-factor.setup'))->assertRedirect(route('admin.dashboard'));
    }

    public function test_customer_is_not_forced_to_use_two_factor(): void
    {
        $customer = User::factory()->create();

        $this->actingAs($customer)->get('/profile')->assertOk();
        $this->actingAs($customer)->get('/admin')->assertForbidden();
    }
}
