<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAlert;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\UserNotice;
use App\Services\Push\Notices;
use App\Services\Push\AdminAlerts;
use App\Services\Push\WebPush;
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
            'sent' => UserNotice::whereNull('user_id')->with('sender:id,name')->latest('id')->limit(20)->get(),
            'links' => self::LINKS,
        ]);
    }

    /** Pages a notification can open (inside this site only). */
    private const LINKS = ['home' => 'Home', 'templates' => 'Templates', 'plans' => 'Plans', 'chat' => 'Chat', 'account' => 'Account', 'notifications' => 'Notifications list'];

    /** Send a notification to a group of users, or only to this admin's own phones as a test. */
    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:60'],
            'body' => ['required', 'string', 'max:200'],
            'link' => ['required', 'in:'.implode(',', array_keys(self::LINKS)).',custom'],
            'path' => ['nullable', 'required_if:link,custom', 'string', 'max:200', 'regex:#^/(?![/\\\\])[A-Za-z0-9/_\-.~?=&%+]*$#'],
            'audience' => ['required', 'in:'.implode(',', array_keys(UserNotice::AUDIENCES)).',me'],
        ], [
            'path.regex' => 'Use a page of this site that starts with /, for example /plans.',
        ]);

        $url = $data['link'] === 'custom' ? $data['path'] : route($data['link'], [], false);

        if ($data['audience'] === 'me') {
            $notice = Notices::toUser($request->user(), 'promo', $data['title'], $data['body'], $url);
            $phones = $notice?->phones ?? 0;

            return back()->with('status', $phones > 0 ? "Test sent to your {$phones} ".str('phone')->plural($phones).'.' : 'Saved, but notifications are not on for any of your phones. Turn them on above first.');
        }

        $notice = Notices::broadcast($request->user(), $data['audience'], $data['title'], $data['body'], $url);

        return back()->with('status', $notice->phones > 0
            ? "Sending to {$notice->phones} ".str('phone')->plural($notice->phones).'. Everyone in this group also sees it in the app\'s notification list.'
            : 'Saved. No phones in this group have notifications on yet, so users will see it in the app\'s notification list (bell at the top).');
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
