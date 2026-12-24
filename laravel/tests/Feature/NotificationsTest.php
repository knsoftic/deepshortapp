<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceSession;
use App\Models\DeviceChangeRequest;
use App\Models\Plan;
use App\Models\PushSubscription;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserNotice;
use App\Services\Push\Notices;
use App\Services\Push\WebPush;
use App\Services\Subscriptions;
use App\Support\Settings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Notifications for users: turning them on, admin sends, personal ones, and what must be refused. */
class NotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        config(['hashing.argon.memory' => 1024, 'hashing.argon.time' => 1]);
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
    }

    private function user(string $role = 'user'): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate(['name' => ucfirst($role).' '.$n, 'whatsapp' => '+92333'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'password' => 'Secret-Pass-123', 'role' => $role, 'status' => 'active', 'device_bound_at' => now()->subDay()]);
    }

    /** @return array{endpoint: string, auth: string} */
    private function phone(User $user): array
    {
        $phone = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/'.$user->id.'-'.bin2hex(random_bytes(6)), 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')];
        $this->actingAs($user)->postJson('/notifications/subscribe', $phone)->assertOk();

        return $phone;
    }

    public function test_an_admin_sends_to_everyone_and_the_phone_shows_it(): void
    {
        $admin = $this->user('admin');
        $user = $this->user();
        $phone = $this->phone($user);

        $this->actingAs($admin)->post('/admin/notifications/send', [
            'title' => 'Eid offer', 'body' => '30% off all plans this week', 'link' => 'plans', 'audience' => 'all',
        ])->assertSessionHas('status');

        Notices::deliver(5);
        $notice = UserNotice::sole();
        $this->assertNotNull($notice->fresh()->done_at);
        $this->assertSame(1, $notice->fresh()->woken);
        Http::assertSent(fn ($r) => $r->url() === $phone['endpoint'] && str_starts_with($r->header('Authorization')[0] ?? '', 'vapid t=') && $r->body() === '');

        // The phone fetches the text from us (never through the push service)
        $this->postJson('/push/pending', $phone)->assertOk()
            ->assertJsonPath('items.0.title', 'Eid offer')
            ->assertJsonPath('items.0.url', '/plans');

        // Wrong secret: nothing, even with the right address
        $this->postJson('/push/pending', ['endpoint' => $phone['endpoint'], 'auth' => 'wrong-secret-value-xx'])->assertJsonCount(0, 'items');

        // In the app's list, then the bell dot goes away
        $this->actingAs($user)->get('/notifications')->assertOk()->assertSee('Eid offer');
        $this->assertSame($notice->id, (int) $user->fresh()->notice_seen_id);
        $this->get('/')->assertOk()->assertDontSee('bell-dot');
    }

    public function test_groups_reach_only_their_users(): void
    {
        $admin = $this->user('admin');
        $paid = $this->user();
        Subscriptions::grant($paid, Plan::where('slug', 'monthly')->firstOrFail(), 'test');
        $free = $this->user();
        $paidPhone = $this->phone($paid);
        $freePhone = $this->phone($free);

        $this->actingAs($admin)->post('/admin/notifications/send', ['title' => 'Thanks for being Pro', 'body' => 'New designs added', 'link' => 'templates', 'audience' => 'paid'])->assertSessionHas('status');
        $this->assertSame(1, UserNotice::sole()->phones);

        $this->postJson('/push/pending', $paidPhone)->assertJsonPath('items.0.title', 'Thanks for being Pro');
        $this->postJson('/push/pending', $freePhone)->assertJsonCount(0, 'items');
        $this->actingAs($free)->get('/notifications')->assertDontSee('Thanks for being Pro');

        // Someone who joins later does not get old offers
        $late = $this->user();
        $late->forceFill(['created_at' => now()->addMinute()])->save();
        $this->actingAs($late)->get('/notifications')->assertDontSee('Thanks for being Pro');

        // "Only me" is a test to the admin's own phones
        $this->phone($admin);
        $this->actingAs($admin)->post('/admin/notifications/send', ['title' => 'Test', 'body' => 'Just me', 'link' => 'home', 'audience' => 'me'])->assertSessionHas('status');
        $this->assertSame($admin->id, UserNotice::latest('id')->first()->user_id);
    }

    public function test_users_hear_about_chat_replies_devices_and_plan_ending(): void
    {
        Settings::save(['contact.chat' => '1']);
        $admin = $this->user('admin');
        $user = $this->user();

        $this->actingAs($admin)->postJson("/admin/chat/{$user->id}", ['body' => 'We fixed it for you'])->assertCreated();
        $chat = UserNotice::where('kind', 'chat')->sole();
        $this->assertSame($user->id, $chat->user_id);
        $this->assertSame('We fixed it for you', $chat->body);
        $this->assertSame('/chat', $chat->url);

        $request = DeviceChangeRequest::create(['user_id' => $user->id, 'status' => 'pending', 'type' => 'add', 'device_hash' => str_repeat('d', 64), 'device_label' => 'Chrome on Android']);
        $this->actingAs($admin)->post("/admin/devices/{$request->id}/reject")->assertSessionHas('status');
        $this->assertSame('Device request declined', UserNotice::where('kind', 'device')->sole()->title);

        Subscription::create(['user_id' => $user->id, 'plan' => 'monthly', 'plan_id' => Plan::where('slug', 'monthly')->value('id'), 'status' => 'active', 'starts_at' => now()->subDays(29), 'ends_at' => now()->addHours(20)]);
        $this->assertSame(1, Notices::planReminders());
        $this->assertSame(0, Notices::planReminders(), 'only once');
        $this->assertSame('Your plan ends tomorrow', UserNotice::where('kind', 'plan')->sole()->title);
    }

    public function test_fake_push_addresses_and_unsafe_links_are_refused(): void
    {
        $user = $this->user();
        $send = fn (string $endpoint) => $this->actingAs($user)->postJson('/notifications/subscribe', ['endpoint' => $endpoint, 'auth' => 'aaaaaaaaaaaaaaaaaaaaaa']);

        $send('https://evil.example.com/collect')->assertStatus(422);
        $send('http://fcm.googleapis.com/fcm/send/x')->assertStatus(422);
        $send('https://fcm.googleapis.com:8443/fcm/send/x')->assertStatus(422);
        $send('https://user:pass@fcm.googleapis.com/fcm/send/x')->assertStatus(422);
        $send('https://127.0.0.1/fcm/send/x')->assertStatus(422);
        $send('https://fcm.googleapis.com.evil.com/x')->assertStatus(422);
        $this->actingAs($user)->postJson('/notifications/subscribe', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/x', 'auth' => '<script>'])->assertStatus(422);
        $this->assertSame(0, PushSubscription::count());

        $this->assertTrue(WebPush::allowedEndpoint('https://web.push.apple.com/QK1'));
        $this->assertTrue(WebPush::allowedEndpoint('https://updates.push.services.mozilla.com/wpush/v2/x'));
        $this->assertTrue(WebPush::allowedEndpoint('https://wns2-bl2p.notify.windows.com/w/?token=x'));

        // Only admins can send, and links stay inside this site
        $this->actingAs($this->user())->post('/admin/notifications/send', ['title' => 'x', 'body' => 'y', 'link' => 'home', 'audience' => 'all'])->assertNotFound();
        $admin = $this->user('admin');
        foreach (['//evil.com/x', '/\\evil.com', 'https://evil.com', 'javascript:alert(1)', '/plans"><script>'] as $path) {
            $this->actingAs($admin)->post('/admin/notifications/send', ['title' => 'x', 'body' => 'y', 'link' => 'custom', 'path' => $path, 'audience' => 'all'])->assertSessionHasErrors('path');
        }
        $this->assertSame(0, UserNotice::count());
        $this->actingAs($admin)->post('/admin/notifications/send', ['title' => 'x', 'body' => 'y', 'link' => 'custom', 'path' => '/t/eid-card', 'audience' => 'all'])->assertSessionHasNoErrors();
    }

    public function test_phones_stop_after_logout_device_change_or_suspension(): void
    {
        $user = $this->user();
        $phone = $this->phone($user);
        Notices::toUser($user, 'promo', 'Hello', 'One', '/');
        $this->postJson('/push/pending', $phone)->assertJsonCount(1, 'items');

        // The account moved to another device: this phone gets nothing and is forgotten
        $user->forceFill(['device_bound_at' => now()])->save();
        Notices::toUser($user, 'promo', 'Hello', 'Two', '/');
        $this->postJson('/push/pending', $phone)->assertJsonCount(0, 'items');
        $this->assertSame(0, PushSubscription::count());

        // Suspended
        $phone = $this->phone($user->fresh());
        $user->forceFill(['status' => 'suspended'])->save();
        $this->postJson('/push/pending', $phone)->assertJsonCount(0, 'items');
        $this->assertSame(0, PushSubscription::count());

        // Log out
        $user->forceFill(['status' => 'active'])->save();
        $this->phone($user->fresh());
        $this->actingAs($user->fresh())->post('/logout');
        $this->assertSame(0, PushSubscription::count());
    }

    public function test_gone_phones_are_removed_while_sending(): void
    {
        $gone = PushSubscription::create(['user_id' => $this->user()->id, 'endpoint' => 'https://updates.push.services.mozilla.com/wpush/v2/gone', 'endpoint_hash' => hash('sha256', 'https://updates.push.services.mozilla.com/wpush/v2/gone')]);
        $live = PushSubscription::create(['user_id' => $this->user()->id, 'endpoint' => 'https://fcm.googleapis.com/fcm/send/live', 'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/live')]);
        $bad = PushSubscription::create(['user_id' => $this->user()->id, 'endpoint' => 'https://10.0.0.5/inside', 'endpoint_hash' => hash('sha256', 'https://10.0.0.5/inside')]);
        Http::fake(['updates.push.services.mozilla.com/*' => Http::response('', 410)]);

        $this->assertSame(1, WebPush::wakeMany(PushSubscription::orderBy('id')->get()));
        $this->assertModelMissing($gone);
        $this->assertModelMissing($bad);
        $this->assertModelExists($live);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '10.0.0.5'));
    }
}
