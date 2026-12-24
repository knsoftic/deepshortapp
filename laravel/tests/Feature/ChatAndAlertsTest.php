<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceSession;
use App\Models\AdminAlert;
use App\Models\ChatMessage;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Push\WebPush;
use App\Support\Settings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Live chat between users and admins, and admin phone alerts (Web Push). */
class ChatAndAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        config(['hashing.argon.memory' => 1024, 'hashing.argon.time' => 1]);
        Settings::save(['contact.chat' => '1']);
    }

    private function user(string $role = 'user'): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate(['name' => ucfirst($role).' '.$n, 'whatsapp' => '+92311'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'password' => 'Secret-Pass-123', 'role' => $role, 'status' => 'active']);
    }

    public function test_users_and_admins_chat_and_only_see_their_own_conversation(): void
    {
        $user = $this->user();
        $other = $this->user();
        $admin = $this->user('admin');

        $this->actingAs($user)->postJson('/chat', ['body' => "Hello\nI paid but no plan"])->assertCreated()->assertJsonPath('message.mine', true);
        $this->actingAs($user)->postJson('/chat', ['body' => 'Please check'])->assertCreated();
        $this->assertSame(1, AdminAlert::where('type', 'chat')->count(), 'one alert per burst');

        // Someone else never sees it
        $this->actingAs($other)->getJson('/chat/messages')->assertJsonCount(0, 'messages');

        // Admin reads (marks read) and replies
        $this->actingAs($admin)->getJson("/admin/chat/{$user->id}/messages")->assertJsonCount(2, 'messages');
        $this->assertSame(0, ChatMessage::where('from_admin', false)->whereNull('read_at')->count());
        $this->actingAs($admin)->postJson("/admin/chat/{$user->id}", ['body' => 'Checking now'])->assertCreated();

        $last = ChatMessage::where('from_admin', false)->max('id');
        $this->actingAs($user)->getJson('/chat/messages?after='.$last)
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.body', 'Checking now')
            ->assertJsonPath('messages.0.mine', false);

        // Users cannot open the admin side
        $this->actingAs($user)->getJson("/admin/chat/{$other->id}/messages")->assertNotFound();
    }

    public function test_chat_can_be_switched_off(): void
    {
        Settings::save(['contact.chat' => '0']);
        $this->actingAs($this->user())->postJson('/chat', ['body' => 'hi'])->assertNotFound();
    }

    public function test_push_wake_is_signed_with_the_site_key(): void
    {
        $admin = $this->user('admin');
        $sub = PushSubscription::create(['user_id' => $admin->id, 'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/abc')]);
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);

        $this->assertTrue(WebPush::wake($sub));

        Http::assertSent(function ($request) {
            if (! preg_match('/^vapid t=([^,]+), k=(.+)$/', $request->header('Authorization')[0] ?? '', $m)) {
                return false;
            }
            [$head, $body, $sig] = explode('.', $m[1]);
            $claims = json_decode(base64_decode(strtr($body, '-_', '+/')), true);
            $raw = base64_decode(strtr($sig, '-_', '+/').str_repeat('=', (4 - strlen($sig) % 4) % 4));
            $int = fn ($b) => "\x02".chr(strlen($b = ltrim($b, "\x00")) + (ord($b[0]) > 0x7f ? 1 : 0)).(ord($b[0]) > 0x7f ? "\x00" : '').$b;
            $seq = $int(substr($raw, 0, 32)).$int(substr($raw, 32));
            $der = "\x30".chr(strlen($seq)).$seq;
            $pem = Crypt::decryptString(DB::table('settings')->where('key', 'push.private')->value('value'));
            $public = openssl_pkey_get_details(openssl_pkey_get_private($pem))['key'];

            return $m[2] === WebPush::publicKey()
                && $claims['aud'] === 'https://fcm.googleapis.com'
                && $request->header('TTL')[0] === '86400'
                && openssl_verify($head.'.'.$body, $der, $public, OPENSSL_ALGO_SHA256) === 1;
        });
    }

    public function test_a_gone_subscription_is_removed(): void
    {
        $sub = PushSubscription::create(['user_id' => $this->user('admin')->id, 'endpoint' => 'https://fcm.googleapis.com/fcm/send/old', 'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/old')]);
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 410)]);

        $this->assertFalse(WebPush::wake($sub));
        $this->assertModelMissing($sub);
    }

    public function test_the_phone_fetches_only_alerts_it_has_not_shown(): void
    {
        $admin = $this->user('admin');
        $endpoint = 'https://fcm.googleapis.com/fcm/send/xyz';
        $phone = ['endpoint' => $endpoint, 'auth' => 'aaaaaaaaaaaaaaaaaaaaaa'];
        Http::fake();

        $this->actingAs($admin)->postJson('/notifications/subscribe', $phone)->assertOk();
        AdminAlert::create(['type' => 'payment', 'title' => 'Payment to approve', 'body' => 'Rs 899', 'url' => '/admin/payments']);

        $this->postJson('/push/pending', $phone)->assertJsonCount(1, 'items')->assertJsonPath('items.0.title', 'Payment to approve');
        // A second wake shows the same one again quietly instead of an empty notification
        $this->postJson('/push/pending', $phone)->assertJsonCount(1, 'items')->assertJsonPath('items.0.again', true);

        // A normal user's phone never gets admin alerts
        $other = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/user', 'auth' => 'bbbbbbbbbbbbbbbbbbbbbb'];
        $this->actingAs($this->user())->postJson('/notifications/subscribe', $other)->assertOk();
        AdminAlert::create(['type' => 'payment', 'title' => 'Another payment', 'body' => 'Rs 899', 'url' => '/admin/payments']);
        $this->postJson('/push/pending', $other)->assertJsonCount(0, 'items');
        $this->actingAs($this->user())->getJson('/admin/notifications/pending?endpoint='.urlencode($endpoint))->assertNotFound();
    }
}
