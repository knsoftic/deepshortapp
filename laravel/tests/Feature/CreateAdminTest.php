<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** The installer's admin step: create the first (main) admin, or recover an admin's password. */
class CreateAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hashing.argon.memory' => 1024, 'hashing.argon.time' => 1]);
    }

    public function test_it_creates_the_main_admin_with_a_strong_password(): void
    {
        $this->artisan('deepshot:create-admin', ['--name' => 'Owner', '--whatsapp' => '03001112233'])
            ->expectsQuestion('Password (8+ characters with upper and lower case letters and a number)', 'Strong-Pass-123')
            ->expectsQuestion('Type the password again', 'Strong-Pass-123')
            ->expectsOutputToContain('is now the main admin')
            ->assertSuccessful();

        $user = User::sole();
        $this->assertSame(['+923001112233', 'admin', 'active'], [$user->whatsapp, $user->role, $user->status]);
        $this->assertTrue(Hash::check('Strong-Pass-123', $user->password));
    }

    public function test_weak_or_mismatched_passwords_are_refused(): void
    {
        $this->artisan('deepshot:create-admin', ['--name' => 'Owner', '--whatsapp' => '03001112233'])
            ->expectsQuestion('Password (8+ characters with upper and lower case letters and a number)', 'weak')
            ->expectsQuestion('Type the password again', 'weak')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_if_none_keeps_an_existing_admin_and_a_known_number_can_get_a_new_password(): void
    {
        $user = User::forceCreate(['name' => 'Ali', 'whatsapp' => '+923004445566', 'password' => 'Old-Pass-123', 'role' => 'admin', 'status' => 'active']);

        $this->artisan('deepshot:create-admin', ['--if-none' => true])->expectsOutputToContain('already exists')->assertSuccessful();

        $this->artisan('deepshot:create-admin', ['--name' => 'Ali', '--whatsapp' => '03004445566'])
            ->expectsConfirmation('Ali already has this number. Make that account an admin?', 'yes')
            ->expectsConfirmation('Also set a new password for this account (forgotten password)?', 'yes')
            ->expectsQuestion('New password (8+ characters with upper and lower case letters and a number)', 'New-Pass-456')
            ->expectsQuestion('Type it again', 'New-Pass-456')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('New-Pass-456', $user->fresh()->password));
        $this->assertSame(1, User::count());
    }
}
