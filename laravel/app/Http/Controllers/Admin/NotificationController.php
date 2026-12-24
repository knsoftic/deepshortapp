<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAlert;
use App\Models\PushSubscription;
use App\Services\Push\AdminAlerts;
use App\Services\Push\WebPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/** Phone notifications for admins: turn on per phone, test, and the alert list. */
class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        try {
            $key = WebPush::publicKey();
        } catch (Throwable $e) {
            $key = null;
        }

        return view('admin.notifications', [
            'publicKey' => $key,
            'devices' => $request->user()->hasMany(PushSubscription::class)->latest()->get(),
            'alerts' => AdminAlert::latest('id')->limit(50)->get(),
        ]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:1000', 'url:https']]);

        PushSubscription::updateOrCreate(
            ['endpoint_hash' => hash('sha256', $data['endpoint'])],
            [
                'user_id' => $request->user()->id,
                'endpoint' => $data['endpoint'],
                'device' => mb_substr((string) $request->userAgent(), 0, 120),
                'last_alert_id' => (int) AdminAlert::max('id'),
            ],
        );

        return response()->json(['ok' => true]);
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
