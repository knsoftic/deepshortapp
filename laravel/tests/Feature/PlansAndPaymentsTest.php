<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceSession;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Template;
use App\Models\User;
use App\Services\Payments\HaoxPay;
use App\Services\Subscriptions;
use App\Support\PaymentSettings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Plans decide which templates a user may download; a plan starts only when a payment
 * is confirmed, by the gateway (signed and double-checked) or by an admin.
 */
class PlansAndPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret-key';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        config(['hashing.argon.memory' => 1024, 'hashing.argon.time' => 1]); // fast test users
        Storage::fake('local');

        PaymentSettings::save([
            'gateway_on' => '1',
            'merchant_id' => '1001',
            'gateway_methods' => 'PKR_Easypaisa,PKR_Jazzcash',
            'callback_ip_check' => '0',
            'manual_on' => '1',
            'manual_proof' => '1',
            'manual_accounts' => "Easypaisa | Deep Shot | 03001112223\nJazzCash | Deep Shot | 03011112223",
        ]);
        PaymentSettings::saveSecret(self::SECRET);
    }

    private function user(string $role = 'user'): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate(['name' => 'User '.$n, 'whatsapp' => '+92300'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'password' => 'Secret-Pass-123', 'role' => $role, 'status' => 'active']);
    }

    private function template(string $name): Template
    {
        return Template::create(['name' => $name, 'slug' => str()->slug($name), 'width' => 400, 'height' => 500, 'layers' => [], 'status' => 'published']);
    }

    private function monthly(): Plan
    {
        return Plan::where('slug', 'monthly')->firstOrFail();
    }

    private function signed(array $data): array
    {
        $data['sign'] = HaoxPay::sign($data, self::SECRET);

        return $data;
    }

    public function test_free_templates_are_open_and_paid_ones_are_locked(): void
    {
        $free = $this->template('Free card');
        $premium = $this->template('Premium card');
        Plan::free()->templates()->attach($free);
        $user = $this->user();

        // New templates go into every paid plan by themselves
        $this->assertTrue($this->monthly()->templates()->whereKey($premium->id)->exists());

        $this->assertTrue(Subscriptions::canUse($user, $free));
        $this->assertTrue(Subscriptions::watermarked($user, $free), 'the Free plan adds a watermark');
        $this->assertFalse(Subscriptions::canUse($user, $premium));

        $this->actingAs($user)->postJson('/t/premium-card/generate', ['format' => 'png'])->assertStatus(403);

        Subscriptions::grant($user, $this->monthly());
        $this->assertTrue(Subscriptions::canUse($user, $premium));
        $this->assertFalse(Subscriptions::watermarked($user, $premium), 'paid plan: no watermark');
        $this->assertTrue(Subscriptions::canUse($this->user('admin'), $premium));
    }

    public function test_each_plan_lists_the_live_templates_it_unlocks(): void
    {
        $monthly = $this->monthly();
        $monthly->templates()->syncWithoutDetaching([$this->template('Eid Card')->id, $this->template('Wedding Card')->id]);
        $draft = Template::create(['name' => 'Secret Draft', 'slug' => 'secret-draft', 'width' => 400, 'height' => 500, 'layers' => [], 'status' => 'draft']);
        $monthly->templates()->syncWithoutDetaching([$draft->id]);

        $this->actingAs($this->user())->get('/plans')
            ->assertOk()
            ->assertSee('See 2 templates')
            ->assertSee('Templates in '.$monthly->name)
            ->assertSeeInOrder(['Eid Card', 'Wedding Card'])
            ->assertDontSee('Secret Draft');
    }
    public function test_users_see_the_word_the_admin_picked_for_templates(): void
    {
        $this->monthly()->templates()->syncWithoutDetaching([$this->template('Eid Card')->id, $this->template('Wedding Card')->id]);
        \App\Support\Settings::save(['brand.item' => 'Design', 'brand.items' => 'Designs']);

        $this->actingAs($this->user())->get('/plans')
            ->assertOk()
            ->assertSee('See 2 designs')
            ->assertSee('Designs in '.$this->monthly()->name)
            ->assertDontSee('See 2 templates');

        $this->get('/templates')->assertOk()->assertSee('Search designs');
    }

    public function test_gateway_checkout_opens_the_payment_page(): void
    {
        $ipVersion = null;
        Http::fake(['payment.skpay.pro/api/pkr/payin/create' => function ($request, array $options) use (&$ipVersion) {
            $ipVersion = $options['force_ip_resolve'] ?? null;

            return Http::response(['code' => '200', 'msg' => 'SUCCESS', 'data' => [
                'referenceId' => 'x', 'orderId' => 'HX123', 'payMethod' => '1', 'payData' => 'https://cashier.example/pay/abc',
            ]]);
        }]);
        $user = $this->user();

        $response = $this->actingAs($user)->post('/plans/monthly/pay/gateway', ['method' => 'PKR_Easypaisa']);

        $payment = Payment::firstOrFail();
        $response->assertRedirect(route('payments.show', $payment))->assertSessionHas('pay_url', 'https://cashier.example/pay/abc');
        $this->assertSame('pending', $payment->status);
        $this->assertSame($this->monthly()->price, $payment->amount);
        Http::assertSent(fn ($request) => $request['amount'] === $payment->amount * 100
            && $request['payMethodCode'] === 'PKR_Easypaisa'
            && $request['sign'] === HaoxPay::sign($request->data(), self::SECRET));
        $this->assertSame('v4', $ipVersion, 'the gateway only allows the server\'s IPv4 address');
    }

    public function test_a_signed_and_confirmed_callback_starts_the_plan_once(): void
    {
        $user = $this->user();
        $plan = $this->monthly();
        $payment = $user->payments()->create(['plan_id' => $plan->id, 'plan_name' => $plan->name, 'method' => 'gateway', 'channel' => 'PKR_Easypaisa', 'reference' => 'DSTEST0001', 'amount' => $plan->price]);
        Http::fake(['payment.skpay.pro/api/pkr/payin/status' => Http::response(['code' => '200', 'data' => ['stat' => 1, 'amount' => $plan->price * 100, 'payOrderId' => 'HX9']])]);

        $body = $this->signed(['merchantId' => 1001, 'referenceId' => 'DSTEST0001', 'payOrderId' => 'HX9', 'amount' => $plan->price * 100, 'stat' => 1, 'payId' => 'TID555', 'timestamp' => 1790035200000]);

        $this->postJson('/payments/haoxpay/notify', $body)->assertOk()->assertSee('SUCCESS');
        $this->postJson('/payments/haoxpay/notify', $body)->assertOk(); // the gateway retries

        $payment->refresh();
        $this->assertSame('paid', $payment->status);
        $this->assertSame('TID555', $payment->transaction_id);
        $this->assertSame(1, $user->subscriptions()->count());
        $this->assertSame($plan->id, $user->activeSubscription()->plan_id);
    }

    public function test_forged_or_underpaid_callbacks_do_not_start_a_plan(): void
    {
        $user = $this->user();
        $plan = $this->monthly();
        $payment = $user->payments()->create(['plan_id' => $plan->id, 'plan_name' => $plan->name, 'method' => 'gateway', 'channel' => 'PKR_Jazzcash', 'reference' => 'DSTEST0002', 'amount' => $plan->price]);

        // Wrong key
        $forged = ['merchantId' => 1001, 'referenceId' => 'DSTEST0002', 'amount' => $plan->price * 100, 'stat' => 1, 'timestamp' => 1];
        $forged['sign'] = HaoxPay::sign($forged, 'guessed-key');
        $this->postJson('/payments/haoxpay/notify', $forged)->assertStatus(400);

        // Signed, but the gateway itself says it is not paid
        Http::fake(['payment.skpay.pro/api/pkr/payin/status' => Http::sequence()
            ->push(['code' => '200', 'data' => ['stat' => 0, 'amount' => $plan->price * 100]])
            ->push(['code' => '200', 'data' => ['stat' => 1, 'amount' => 100]])]);
        $body = $this->signed(['merchantId' => 1001, 'referenceId' => 'DSTEST0002', 'amount' => $plan->price * 100, 'stat' => 1, 'timestamp' => 2]);
        $this->postJson('/payments/haoxpay/notify', $body)->assertStatus(503);
        $this->assertSame('pending', $payment->fresh()->status);

        // Paid less than the price: an admin has to look
        $this->postJson('/payments/haoxpay/notify', $body)->assertOk();
        $this->assertSame('review', $payment->fresh()->status);
        $this->assertNull($user->activeSubscription());
    }

    public function test_manual_payment_waits_for_admin_approval(): void
    {
        $user = $this->user();
        $admin = $this->user('admin');

        $this->actingAs($user)->post('/plans/monthly/pay/manual', [
            'account' => 1,
            'transaction_id' => '4123 4567 890',
            'sender_number' => '0301 7654321',
            'proof' => UploadedFile::fake()->image('receipt.png', 600, 1200),
        ])->assertRedirect();

        $payment = Payment::firstOrFail();
        $this->assertSame('review', $payment->status);
        $this->assertSame('41234567890', $payment->transaction_id);
        $this->assertSame('+923017654321', $payment->sender_number);
        $this->assertStringStartsWith('JazzCash', $payment->channel);
        Storage::disk('local')->assertExists($payment->proof_path);
        $this->assertNull($user->activeSubscription(), 'no plan before approval');

        // The same TID cannot buy a second plan
        $this->actingAs($this->user())->post('/plans/monthly/pay/manual', [
            'account' => 0, 'transaction_id' => '41234567890', 'sender_number' => '03001231234',
            'proof' => UploadedFile::fake()->image('again.png'),
        ])->assertSessionHasErrors('transaction_id');

        // Only the owner and admins see the screenshot
        $this->actingAs($this->user())->get(route('payments.proof', $payment))->assertNotFound();
        $this->actingAs($user)->get(route('payments.proof', $payment))->assertOk();

        $this->actingAs($admin)->post(route('admin.payments.approve', $payment))->assertRedirect();
        $this->actingAs($admin)->post(route('admin.payments.approve', $payment))->assertStatus(422); // no double approval

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame($admin->id, $payment->fresh()->reviewed_by);
        $this->assertSame(1, $user->subscriptions()->count());
    }

    public function test_admin_can_reject_with_a_reason(): void
    {
        $user = $this->user();
        $plan = $this->monthly();
        $payment = $user->payments()->create(['plan_id' => $plan->id, 'plan_name' => $plan->name, 'method' => 'manual', 'channel' => 'Easypaisa', 'reference' => 'DSTEST0003', 'amount' => $plan->price, 'status' => 'review', 'transaction_id' => 'ABC123456']);

        $this->actingAs($this->user('admin'))->post(route('admin.payments.reject', $payment), ['note' => 'TID not found'])->assertRedirect();

        $this->assertSame('rejected', $payment->fresh()->status);
        $this->actingAs($user)->get(route('payments.show', $payment))->assertOk()->assertSee('TID not found');
        $this->assertNull($user->activeSubscription());
    }
    public function test_an_admin_gives_any_plan_for_a_limited_time(): void
    {
        $admin = $this->user('admin');
        $user = $this->user();
        $plan = $this->monthly();
        $paid = $this->template('Gold card');
        $paid->plans()->sync([$plan->id]);

        $this->actingAs($admin)->post(route('admin.users.grant-timed', $user), ['plan' => $plan->id, 'length' => '60', 'note' => 'trial'])->assertSessionHasNoErrors();
        $sub = $user->activeSubscription();
        $this->assertSame($plan->id, $sub->plan_id);
        $this->assertEqualsWithDelta(60, now()->diffInMinutes($sub->ends_at), 1);
        $this->assertSame('Limited access · 1 hour · trial', $sub->note);
        $this->assertTrue(\App\Services\Subscriptions::canUse($user, $paid));
        $this->assertTrue(\App\Models\UserNotice::where('user_id', $user->id)->where('title', 'Monthly plan unlocked for 1 hour')->exists());
        $this->actingAs($user)->get('/')->assertSee('1 hour left');

        // When the hour is over the plan is gone by itself
        $this->travel(61)->minutes();
        \App\Services\Subscriptions::forget();
        $this->assertNull($user->fresh()->activeSubscription());
        $this->assertFalse(\App\Services\Subscriptions::canUse($user->fresh(), $paid));
        $this->travelBack();

        // Custom length: 3 days; more than a year, a free plan or a non-admin is refused
        $this->actingAs($admin)->post(route('admin.users.grant-timed', $user), ['plan' => $plan->id, 'length' => 'custom', 'amount' => 3, 'unit' => 'days'])->assertSessionHasNoErrors();
        $this->assertSame('4 days left', $user->fresh()->activeSubscription()->timeLeft()); // 3 days added after the hour still running
        $this->actingAs($admin)->post(route('admin.users.grant-timed', $user), ['plan' => $plan->id, 'length' => 'custom', 'amount' => 60, 'unit' => 'weeks'])->assertSessionHasErrors('amount');
        $free = \App\Models\Plan::where('is_free', true)->first();
        if ($free) {
            $this->actingAs($admin)->post(route('admin.users.grant-timed', $user), ['plan' => $free->id, 'length' => '60'])->assertSessionHasErrors('plan');
        }
        $this->actingAs($this->user())->post(route('admin.users.grant-timed', $user), ['plan' => $plan->id, 'length' => '60'])->assertNotFound();
        $this->assertSame('1 hour 30 minutes', \App\Services\Subscriptions::lengthLabel(90));
        $this->assertSame('2 weeks', \App\Services\Subscriptions::lengthLabel(20160));
    }
}