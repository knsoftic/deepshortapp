<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceSession;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The "Install app" popup: on the sign-in pages and the app, quiet on the editing screens and in Admin. */
class InstallPromptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        config(['hashing.argon.memory' => 1024, 'hashing.argon.time' => 1]);
    }

    private function user(string $role): User
    {
        return User::forceCreate(['name' => ucfirst($role), 'whatsapp' => $role === 'admin' ? '+923440000001' : '+923440000002', 'password' => 'Secret-Pass-123', 'role' => $role, 'status' => 'active']);
    }

    public function test_sign_in_and_app_pages_offer_install_by_themselves(): void
    {
        foreach ([route('login'), route('register')] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('data-install-sheet hidden data-auto="1"', false)
                ->assertSee('data-install-go', false)
                ->assertSee('Add to Home Screen')
                ->assertDontSee('data-ios-sheet', false);
        }

        $this->actingAs($this->user('user'))->get(route('home'))->assertOk()
            ->assertSee('data-install-sheet hidden data-auto="1"', false)
            ->assertSee('data-install hidden', false);
    }

    public function test_admin_pages_have_install_without_the_automatic_popup(): void
    {
        $this->actingAs($this->user('admin'))->get(route('admin.dashboard'))->assertOk()
            ->assertSee('data-install-sheet hidden data-auto="0"', false);
    }
}
