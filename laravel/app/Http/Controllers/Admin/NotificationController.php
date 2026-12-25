<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAlert;
use App\Models\Plan;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\UserNotice;
use App\Services\Push\Notices;
use App\Services\Push\AdminAlerts;
use App\Services\Push\WebPush;
use App\Services\NoticeImages;
use App\Support\Phone;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/** Notifications: admin phone alerts, and notifications an admin sends to users. */
class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        try {
            $key = WebPush::publicKey();
        } catch (Throwable $e) {
            $key = null;
        }

        $phones = [];
        foreach (array_keys(UserNotice::AUDIENCES) as $audience) {
            $phones[$audience] = Notices::phones($audience)->count();
        }

        return view('admin.notifications', [
            'publicKey' => $key,
            'devices' => $request->user()->hasMany(PushSubscription::class)->latest()->get(),
            'alerts' => AdminAlert::latest('id')->limit(30)->get(),
            'phones' => $phones,
            'users' => User::where('status', 'active')->count(),
            'sent' => UserNotice::where('kind', 'promo')->whereNotNull('sent_by')->with('sender:id,name', 'plan:id,name', 'user:id,name')->latest('id')->limit(20)->get(),
            'links' => self::LINKS,
            'plans' => Plan::where('is_free', false)->orderBy('sort')->get(['id', 'name']),
        ]);
    }

    /** Pages a notification can open (inside this site only). */
    private const LINKS = ['home' => 'Home', 'templates' => 'Templates', 'plans' => 'Plans', 'chat' => 'Chat', 'account' => 'Account', 'notifications' => 'Notifications list'];

    /**
     * Send a notification: to a group, one plan's users, one person (by WhatsApp number),
     * or only this admin's own phones as a test. It can carry a style, a longer message,
     * a picture, a button, a popup on the next app open and an end date.
     */
    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:60'],
            'body' => ['required', 'string', 'max:200'],
            'details' => ['nullable', 'string', 'max:2000'],
            'style' => ['nullable', 'in:'.implode(',', array_keys(UserNotice::STYLES))],
            'image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp', 'max:6144'],
            'button' => ['nullable', 'string', 'max:24'],
            'link' => ['required', 'in:'.implode(',', array_keys(self::LINKS)).',custom'],
            'path' => ['nullable', 'required_if:link,custom', 'string', 'max:200', 'regex:#^/(?![/\\\\])[A-Za-z0-9/_\-.~?=&%+]*$#'],
            'audience' => ['required', 'in:'.implode(',', array_keys(UserNotice::AUDIENCES)).',plan,person,me'],
            'plan_id' => ['nullable', 'required_if:audience,plan', 'integer', 'exists:plans,id'],
            'whatsapp' => ['nullable', 'required_if:audience,person', 'string', 'max:25'],
            'popup' => ['nullable', 'boolean'],
            'expires_in' => ['nullable', 'integer', 'in:0,1,2,3,7,14,30'],
        ], [
            'path.regex' => 'Use a page of this site that starts with /, for example /plans.',
            'plan_id.required_if' => 'Pick the plan.',
            'whatsapp.required_if' => 'Enter the person\'s WhatsApp number.',
        ]);

        $person = null;
        if ($data['audience'] === 'person') {
            $number = Phone::normalize($data['whatsapp']);
            $person = $number ? User::where('whatsapp', $number)->first() : null;
            if ($person === null) {
                throw ValidationException::withMessages(['whatsapp' => 'No account uses this WhatsApp number.']);
            }
        }

        $url = $data['link'] === 'custom' ? $data['path'] : route($data['link'], [], false);
        $extra = [
            'style' => $data['style'] ?? 'info',
            'details' => $data['details'] ?? null,
            'button' => filled($data['button'] ?? null) ? strip_tags($data['button']) : null,
            'popup' => (bool) ($data['popup'] ?? false),
            'expires_at' => ! empty($data['expires_in']) ? now()->addDays((int) $data['expires_in']) : null,
        ];

        if (isset($data['image'])) {
            try {
                $extra['image'] = NoticeImages::store($data['image']);
            } catch (\RuntimeException $e) {
                throw ValidationException::withMessages(['image' => $e->getMessage()]);
            }
        }

        if ($data['audience'] === 'me' || $person) {
            $target = $person ?? $request->user();
            $notice = Notices::broadcast($request->user(), 'user', $data['title'], $data['body'], $url, $extra + ['user_id' => $target->id]);
            $phones = $notice->phones;

            if ($person) {
                return back()->with('status', "Sent to {$person->name}".($phones > 0 ? " ({$phones} ".str('phone')->plural($phones).').' : '. Notifications are not on for their phone, so they will see it in the app.'));
            }

            return back()->with('status', $phones > 0 ? "Test sent to your {$phones} ".str('phone')->plural($phones).'.' : 'Saved, but notifications are not on for any of your phones. Turn them on above first.');
        }

        $notice = Notices::broadcast($request->user(), $data['audience'], $data['title'], $data['body'], $url, $extra + ['plan_id' => $data['audience'] === 'plan' ? (int) $data['plan_id'] : null]);

        return back()->with('status', $notice->phones > 0
            ? "Sending to {$notice->phones} ".str('phone')->plural($notice->phones).'. Everyone in this group also sees it in the app\'s notification list.'
            : 'Saved. No phones in this group have notifications on yet, so users will see it in the app\'s notification list (bell at the top).');
    }

    /**
     * Asked every few seconds by an open admin page: alerts newer than the last one it
     * has seen, and how many chats wait for a reply. The page shows them and plays a tune.
     */
    public function live(Request $request): JsonResponse
    {
        $after = max(0, (int) $request->query('after'));
        $latest = (int) AdminAlert::max('id');
        $alerts = AdminAlert::where('id', '>', $after)->orderBy('id')->limit(5)->get(['id', 'type', 'title', 'body', 'url']);

        return response()->json([
            'last' => $latest,
            'alerts' => $alerts->map(fn (AdminAlert $a) => ['id' => $a->id, 'type' => $a->type, 'title' => $a->title, 'body' => $a->body, 'url' => $a->url])->values(),
            'chats' => \App\Models\ChatMessage::where('from_admin', false)->whereNull('read_at')->distinct()->count('user_id'),
        ])->header('Cache-Control', 'no-store');
    }

    public function unsubscribe(Request $request, PushSubscription $subscription): RedirectResponse
    {
        abort_unless($subscription->user_id === $request->user()->id, 404);
        $subscription->delete();

        return back()->with('status', 'Notifications turned off for that phone.');
    }

    public function test(): RedirectResponse
    {
        AdminAlerts::send('test', 'Deep Shot notifications work', 'You will get alerts for chats, payments, device requests and sign-ups.', route('admin.notifications', [], false));

        return back()->with('status', 'Test sent. It should arrive on your phones within a few seconds.');
    }

    /**
     * Asked by the service worker right after a push: the alerts this phone has not shown yet.
     * Always answers with something so the phone never shows an empty notification.
     */
    public function pending(Request $request): JsonResponse
    {
        $subscription = PushSubscription::where('endpoint_hash', hash('sha256', (string) $request->query('endpoint')))
            ->where('user_id', $request->user()->id)->first();

        $alerts = AdminAlert::where('id', '>', $subscription?->last_alert_id ?? (int) AdminAlert::max('id') - 1)
            ->orderBy('id')->limit(5)->get(['id', 'title', 'body', 'url']);

        if ($subscription && $alerts->isNotEmpty()) {
            $subscription->update(['last_alert_id' => $alerts->max('id'), 'last_used_at' => now()]);
        }

        return response()->json(['alerts' => $alerts->map(fn ($a) => ['title' => $a->title, 'body' => $a->body, 'url' => $a->url, 'tag' => 'ds-'.$a->id])]);
    }
}
