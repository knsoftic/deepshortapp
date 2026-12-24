<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceSession;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Several admins; the main admin cannot be removed and is the only one who can remove others. */
class AdminsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        config(['hashing.argon.memory' => 1024, 'hashing.argon.time' => 1]);
        Http::fake();
    }

    private function person(string $number, string $role = 'user'): User
    {
        return User::forceCreate(['name' => 'Person '.$number, 'whatsapp' => '+92300'.$number, 'password' => 'Secret-Pass-123', 'role' => $role, 'status' => 'active']);
    }

    public function test_admins_add_admins_but_only_the_main_admin_removes_them(): void
    {
        $owner = $this->person('1000001', 'admin');
        $helper = $this->person('1000002');
        $third = $this->person('1000003');

        // Any admin can add one by WhatsApp number
        $this->actingAs($owner)->post('/admin/admins', ['whatsapp' => '0300 1000002'])->assertSessionHas('status');
        $this->assertTrue($helper->fresh()->isAdmin());
        $this->actingAs($helper->fresh())->post('/admin/admins', ['whatsapp' => '03001000003'])->assertSessionHas('status');
        $this->assertTrue($third->fresh()->isAdmin());

        // Unknown number
        $this->actingAs($owner)->post('/admin/admins', ['whatsapp' => '03001000999'])->assertSessionHasErrors('whatsapp');

        // A normal admin cannot remove or suspend the main admin or another admin
        $this->actingAs($helper->fresh())->post("/admin/users/{$owner->id}/role", ['role' => 'user'])->assertSessionHasErrors('account');
        $this->actingAs($helper->fresh())->post("/admin/users/{$owner->id}/status", ['status' => 'suspended'])->assertSessionHasErrors('account');
        $this->actingAs($helper->fresh())->post("/admin/users/{$third->id}/role", ['role' => 'user'])->assertSessionHasErrors('account');
        $this->assertTrue($owner->fresh()->isAdmin());
        $this->assertTrue($owner->fresh()->isActive());
        $this->assertTrue($third->fresh()->isAdmin());

        // The main admin can
        $this->actingAs($owner)->post("/admin/users/{$third->id}/role", ['role' => 'user'])->assertSessionHas('status');
        $this->assertFalse($third->fresh()->isAdmin());
        $this->actingAs($third->fresh())->get('/admin')->assertNotFound();

        $this->assertSame(2, \App\Models\AdminAlert::where('type', 'admin')->where('title', 'like', 'New admin%')->count());
    }
}
