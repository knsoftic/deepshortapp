<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Accounts use a WhatsApp number, live on one device only, and a copied device
 * cookie is caught once the token has changed.
 */
class DeviceLockTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Secret-Pass-123';

    protected function setUp(): void
    {
        parent::setUp();
        // Sessions live in the database so every request starts from a fresh session object, as on a real server.
        config(['deepshot.login.min_form_seconds' => 0, 'session.driver' => 'database']);
    }

    /** A "browser": its own cookies, sent with every request and updated from every reply. */
    private function browser(): array
    {
        return ['ds_device' => Str::random(64)];
    }

    private function send(array &$jar, string $method, string $uri, array $data = [], bool $keepCookies = true): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['cookie']->flushQueuedCookies();
        $this->defaultCookies = [];
        $this->withCookies($jar);

        $response = $this->call($method, $uri, $data, $this->prepareCookiesForRequest());

        if ($keepCookies) {
            foreach ($response->headers->getCookies() as $cookie) {
                $value = $response->getCookie($cookie->getName())?->getValue();
                if ($value !== null) {
                    $jar[$cookie->getName()] = $value;
                }
            }
        }

        return $response;
    }

    private function register(array &$jar, string $number = '0300 1234567'): TestResponse
    {
        $this->send($jar, 'GET', '/register');

        return $this->send($jar, 'POST', '/register', [
            '_token' => csrf_token(),
            'name' => 'Ali Khan',
            'whatsapp' => $number,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]);
    }

    private function login(array &$jar, string $number = '03001234567'): TestResponse
    {
        $this->send($jar, 'GET', '/login');

        return $this->send($jar, 'POST', '/login', ['_token' => csrf_token(), 'whatsapp' => $number, 'password' => self::PASSWORD]);
    }

    public function test_sign_up_uses_whatsapp_number_and_locks_the_device(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $phone = $this->browser();

        $this->register($phone)->assertRedirect(route('home'));

        $user = User::sole();
        $this->assertSame('+923001234567', $user->whatsapp);
        $this->assertNotNull($user->device_hash);
        $this->send($phone, 'GET', '/')->assertOk();
    }

    public function test_the_same_number_cannot_sign_up_twice(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $first = $this->browser();
        $this->register($first);

        $second = $this->browser();
        $response = $this->register($second, '+92 300 1234567');
        $response->assertRedirect('/register');
        $this->assertSame(['whatsapp'], array_keys($response->exception->errors()));
        $this->assertSame(1, User::count());
    }

    public function test_right_password_on_another_phone_is_blocked(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $owner = $this->browser();
        $this->register($owner);

        $friend = $this->browser();
        $this->login($friend)->assertRedirect(route('device.locked'));
        $this->send($friend, 'GET', '/')->assertRedirect(route('login'));
    }

    public function test_logging_out_does_not_free_the_account_for_another_phone(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $owner = $this->browser();
        $this->register($owner);
        $this->send($owner, 'POST', '/logout', ['_token' => csrf_token()]);

        $friend = $this->browser();
        $this->login($friend)->assertRedirect(route('device.locked'));

        $this->login($owner)->assertRedirect(route('home'));
    }

    public function test_a_copied_device_cookie_is_caught_after_the_token_changes(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $owner = $this->browser();
        $this->register($owner);
        $copy = $owner; // every cookie copied to a second phone

        $this->travel(16)->minutes();
        $this->send($owner, 'GET', '/')->assertOk();      // gets a new device token
        $this->assertNotSame($copy['ds_device'], $owner['ds_device']);
        $this->send($owner, 'GET', '/')->assertOk();      // uses it: the old one is now dead

        $this->travel(2)->minutes();
        $this->send($copy, 'GET', '/')->assertRedirect(route('login'));

        $user = User::sole();
        $this->assertSame(1, $user->device_flags);
        $this->assertNull($user->session_key);
        $this->send($owner, 'GET', '/')->assertRedirect(route('login')); // every session ended

        $this->login($copy)->assertRedirect(route('device.locked'));      // the copy cannot get back in
        $this->login($owner)->assertRedirect(route('home'));              // the real phone can
    }

    public function test_a_lost_reply_on_a_weak_network_is_not_taken_as_sharing(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $owner = $this->browser();
        $this->register($owner);

        $this->travel(16)->minutes();
        $this->send($owner, 'GET', '/', [], keepCookies: false)->assertOk(); // new token never arrived
        $this->travel(3)->minutes();
        $this->send($owner, 'GET', '/')->assertOk();   // old token still fine, new one sent again
        $this->send($owner, 'GET', '/')->assertOk();   // now on the new token

        $this->assertSame(0, User::sole()->device_flags);
    }

    public function test_a_request_already_on_its_way_during_the_change_is_allowed(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $owner = $this->browser();
        $this->register($owner);
        $old = $owner;

        $this->travel(16)->minutes();
        $this->send($owner, 'GET', '/')->assertOk();
        $this->send($owner, 'GET', '/')->assertOk();
        $this->send($old, 'GET', '/', [], keepCookies: false)->assertOk(); // seconds later: in flight

        $this->assertSame(0, User::sole()->device_flags);
    }

    public function test_an_admin_can_allow_a_second_device_and_take_it_away(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $phone = $this->browser();
        $this->register($phone);

        $tablet = $this->browser();
        $this->login($tablet)->assertRedirect(route('device.locked'));
        $this->send($tablet, 'POST', '/device-locked', ['_token' => csrf_token(), 'type' => 'add'])->assertRedirect(route('device.locked'));
        $request = \App\Models\DeviceChangeRequest::sole();
        $this->assertSame('add', $request->type);

        $request->load('user')->approveAsExtra();

        // Both devices work at the same time, each with its own session
        $this->login($tablet)->assertRedirect(route('home'));
        $this->send($tablet, 'GET', '/')->assertOk();
        $this->send($phone, 'GET', '/')->assertOk();
        $this->send($tablet, 'GET', '/')->assertOk();

        // A third one is still blocked
        $third = $this->browser();
        $this->login($third)->assertRedirect(route('device.locked'));

        // A copied cookie of the second device is caught like on the first
        $copy = $tablet;
        $this->travel(16)->minutes();
        $this->send($tablet, 'GET', '/')->assertOk();
        $this->send($tablet, 'GET', '/')->assertOk();
        $this->travel(2)->minutes();
        $this->send($copy, 'GET', '/')->assertRedirect(route('login'));
        $this->send($phone, 'GET', '/')->assertOk();

        // Removing the extra device signs it out; the first device keeps working
        $this->login($tablet)->assertRedirect(route('home'));
        User::sole()->extraDevices()->delete();
        $this->send($tablet, 'GET', '/')->assertRedirect(route('login'));
        $this->login($tablet)->assertRedirect(route('device.locked'));
        $this->send($phone, 'GET', '/')->assertOk();
    }

    public function test_the_admin_cannot_allow_more_devices_than_the_limit(): void
    {
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \App\Http\Middleware\EnsureDeviceSession::class]);
        $user = User::forceCreate(['name' => 'Sara', 'whatsapp' => '+923009999999', 'password' => self::PASSWORD, 'status' => 'active', 'device_hash' => str_repeat('a', 64)]);
        $user->extraDevices()->create(['device_hash' => str_repeat('b', 64)]);
        $request = \App\Models\DeviceChangeRequest::create(['user_id' => $user->id, 'status' => 'pending', 'type' => 'add', 'device_hash' => str_repeat('c', 64)]);
        $admin = User::forceCreate(['name' => 'Boss', 'whatsapp' => '+923008888888', 'password' => self::PASSWORD, 'role' => 'admin', 'status' => 'active']);

        $this->actingAs($admin)->post("/admin/devices/{$request->id}/approve", ['as' => 'add'])->assertSessionHasErrors('device');
        $this->assertSame(1, $user->extraDevices()->count());
        $this->assertSame('pending', $request->fresh()->status);
    }
    public function test_site_settings_can_raise_the_limit_but_each_device_still_needs_approval(): void
    {
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \App\Http\Middleware\EnsureDeviceSession::class]);
        $admin = User::forceCreate(['name' => 'Boss', 'whatsapp' => '+923008888888', 'password' => self::PASSWORD, 'role' => 'admin', 'status' => 'active']);
        $user = User::forceCreate(['name' => 'Sara', 'whatsapp' => '+923009999999', 'password' => self::PASSWORD, 'status' => 'active', 'device_hash' => str_repeat('a', 64)]);
        $user->extraDevices()->create(['device_hash' => str_repeat('b', 64)]);

        // The admin picks 3 devices per user in Site settings
        $this->actingAs($admin)->put('/admin/settings', ['device__max_user' => '3', 'device__max_admin' => '8', 'brand__name' => 'Deep Shot'])->assertSessionHasNoErrors();
        $this->assertSame(3, \App\Security\DeviceGuard::maxDevices($user));
        $this->assertSame(8, \App\Security\DeviceGuard::maxDevices($admin));

        // Raising the limit adds nothing by itself: the third device waits for approval
        $this->assertSame(1, $user->extraDevices()->count());
        $request = \App\Models\DeviceChangeRequest::create(['user_id' => $user->id, 'status' => 'pending', 'type' => 'add', 'device_hash' => str_repeat('c', 64)]);
        $this->post("/admin/devices/{$request->id}/approve", ['as' => 'add'])->assertSessionHasNoErrors();
        $this->assertSame(2, $user->extraDevices()->count());

        // A made-up value falls back to the strictest choice
        $this->put('/admin/settings', ['device__max_user' => '99', 'brand__name' => 'Deep Shot']);
        $this->assertSame(1, \App\Security\DeviceGuard::maxDevices($user->fresh()));
    }
    public function test_a_paid_transfer_moves_the_account_once_the_payment_is_approved(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        \Illuminate\Support\Facades\Storage::fake('local');
        \App\Support\PaymentSettings::save(['manual_on' => '1', 'manual_proof' => '0', 'manual_accounts' => "Easypaisa | Deep Shot | 03001112223"]);

        $phone = $this->browser();
        $this->register($phone);
        $newPhone = $this->browser();
        $this->login($newPhone)->assertRedirect(route('device.locked'));

        // Off by default: only the approval request is offered
        $this->send($newPhone, 'GET', '/device-locked')->assertOk()->assertDontSee('Move right away');
        $this->send($newPhone, 'POST', '/device-locked/transfer/manual', ['_token' => csrf_token()])->assertNotFound();

        \App\Support\Settings::save(['device.transfer_fee' => '300']);
        $this->send($newPhone, 'GET', '/device-locked')->assertOk()->assertSee('Move right away')->assertSee('Rs 300');

        $this->send($newPhone, 'POST', '/device-locked/transfer/manual', [
            '_token' => csrf_token(), 'account' => 0, 'transaction_id' => 'TID 1234 5678', 'sender_number' => '0301 7654321',
        ])->assertRedirect(route('device.locked'));

        $payment = \App\Models\Payment::sole();
        $user = User::sole();
        $this->assertSame('device_transfer', $payment->purpose);
        $this->assertSame('review', $payment->status);
        $this->assertSame(300, $payment->amount);
        $this->assertNull($payment->plan_id);
        $this->assertSame($user->id, $payment->user_id);
        $this->assertTrue(\App\Models\UserNotice::where('user_id', $user->id)->where('title', 'Moving your account to a new device')->exists(), 'the owner is warned');

        // Still locked until the payment is approved; a second payment is refused
        $this->login($newPhone)->assertRedirect(route('device.locked'));
        $this->send($newPhone, 'GET', '/device-locked')->assertSee('is being checked');
        $this->send($newPhone, 'POST', '/device-locked/transfer/manual', ['_token' => csrf_token(), 'account' => 0, 'transaction_id' => 'OTHER123456', 'sender_number' => '03017654321'])->assertRedirect();
        $this->assertSame(1, \App\Models\Payment::count());

        // The admin approves the payment: the account moves by itself, the old phone is signed out
        $admin = User::forceCreate(['name' => 'Boss', 'whatsapp' => '+923008888888', 'password' => self::PASSWORD, 'role' => 'admin', 'status' => 'active']);
        \App\Services\Payments\Payments::markPaid($payment, $admin);

        $this->assertSame('approved', \App\Models\DeviceChangeRequest::sole()->status);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertNull($user->fresh()->activeSubscription(), 'a transfer fee buys no plan');
        $this->login($newPhone)->assertRedirect(route('home'));
        $this->send($phone, 'GET', '/')->assertRedirect(route('login'));

        // Admin accounts always need approval from a device they already use
        $this->assertFalse(\App\Services\DeviceTransfer::availableFor($admin));
    }
}