<?php

namespace Tests\Feature;

use App\Models\User;
use App\Security\DeviceGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** The live site keeps one address, and an old form never ends on a dead "expired" page. */
class LiveAddressTest extends TestCase
{
    use RefreshDatabase;

    private function live(): void
    {
        $this->app['env'] = 'production';
        config(['app.url' => 'https://deep-short.site']);
    }

    public function test_http_and_www_go_to_the_one_https_address(): void
    {
        $this->live();

        $this->get('http://deep-short.site/login?x=1')->assertStatus(301)->assertRedirect('https://deep-short.site/login?x=1');
        $this->get('https://www.deep-short.site/register')->assertStatus(301)->assertRedirect('https://deep-short.site/register');
        $this->post('http://www.deep-short.site/login')->assertStatus(308)->assertRedirect('https://deep-short.site/login');
        $this->get('https://deep-short.site/login')->assertOk();
    }

    public function test_nothing_is_redirected_on_a_local_copy(): void
    {
        config(['app.url' => 'https://deep-short.site']);

        $this->get('http://127.0.0.1:8000/login')->assertOk();
    }

    public function test_an_expired_form_opens_again_with_a_message(): void
    {
        Route::middleware('web')->post('/_expired', fn () => abort(419));

        $this->from('/register')->post('/_expired', ['name' => 'Ali', 'password' => 'Secret123'])
            ->assertRedirect('/register')
            ->assertSessionHas('warning')
            ->assertSessionHasInput('name', 'Ali')
            ->assertSessionMissing('_old_input.password');

        $this->postJson('/_expired')->assertStatus(419);
    }

    public function test_admins_may_use_more_devices_than_users(): void
    {
        $user = User::forceCreate(['name' => 'Sara', 'whatsapp' => '+923001110000', 'password' => 'x', 'status' => 'active']);
        $admin = User::forceCreate(['name' => 'Boss', 'whatsapp' => '+923001110001', 'password' => 'x', 'role' => 'admin', 'status' => 'active']);

        $this->assertSame(2, DeviceGuard::maxDevices($user));
        $this->assertSame(5, DeviceGuard::maxDevices($admin));
        $this->assertSame(2, DeviceGuard::maxDevices());
    }
}
