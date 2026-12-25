<?php

namespace App\Http\Controllers;

use App\Models\AdminAlert;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserNotice;
use App\Security\DeviceGuard;
use App\Services\Push\WebPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Notifications for everyone: the in-app list, turning them on for this phone,
 * and the call the phone makes after a push to fetch what to show.
 */
class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $notices = UserNotice::for($user)->latest('id')->limit(40)->get();
        $seen = (int) $user->notice_seen_id;

        if ($notices->isNotEmpty() && $notices->first()->id > $seen) {
            $user->forceFill(['notice_seen_id' => $notices->first()->id])->save();
        }

        return view('pages.notifications', ['notices' => $notices, 'seen' => $seen]);
    }

    /** "Got it" on the popup notification: it does not come back. */
    public function dismiss(Request $request, UserNotice $notice): JsonResponse|\Illuminate\Http\RedirectResponse
    {
        $user = $request->user();
        abort_unless(UserNotice::for($user)->whereKey($notice->id)->exists(), 404);

        if ($notice->id > (int) $user->popup_seen_id) {
            $user->forceFill(['popup_seen_id' => $notice->id])->save();
        }

        return $request->expectsJson() ? response()->json(['ok' => true]) : ($request->input('go') === 'open' ? redirect($notice->url) : back());
    }

    /** Picture of an admin notification (offers and news, so no sign-in needed; the name cannot be guessed). */
    public function image(string $name): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $path = \App\Services\NoticeImages::path($name);
        abort_if($path === null || ! UserNotice::where('image', $name)->exists(), 404);

        return response()->file($path, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=2592000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }

    /** Links this browser's push subscription to the signed-in user and this approved device. */
    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:1000', function ($attribute, $value, $fail) {
                if (! WebPush::allowedEndpoint((string) $value)) {
                    $fail('This browser\'s notification service is not supported.');
                }
            }],
            'auth' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);

        $user = $request->user();
        $slot = DeviceGuard::slot($user, $request);
        abort_if($slot === null, 403);

        $subscription = PushSubscription::firstOrNew(['endpoint_hash' => hash('sha256', $data['endpoint'])]);
        if (! $subscription->exists || $subscription->user_id !== $user->id) {
            // Start from now: a phone never gets older notifications or another account's.
            $subscription->last_alert_id = (int) AdminAlert::max('id');
            $subscription->last_notice_id = (int) UserNotice::max('id');
        }

        $subscription->fill([
            'user_id' => $user->id,
            'endpoint' => $data['endpoint'],
            'auth_hash' => hash('sha256', $data['auth']),
            'device' => mb_substr(DeviceGuard::label($request), 0, 120),
            'slot_id' => $slot instanceof UserDevice ? $slot->id : 0,
            'slot_bound_at' => $slot->device_bound_at,
        ])->save();

        return response()->json(['ok' => true]);
    }

    /**
     * Asked by the service worker right after a push: what this phone has not shown yet.
     * The phone proves it is that browser with the subscription's private auth secret,
     * which the push service never sees. Device moved, removed or account suspended: nothing.
     */
    public function pending(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:1000'],
            'auth' => ['nullable', 'string', 'max:64'],
        ]);

        $subscription = PushSubscription::with('user')->where('endpoint_hash', hash('sha256', $data['endpoint']))->first();
        $user = $subscription?->user;

        $proven = $subscription !== null && $user !== null && ($subscription->auth_hash !== null
            ? hash_equals($subscription->auth_hash, hash('sha256', (string) ($data['auth'] ?? '')))
            : $request->user()?->id === $user->id); // phones saved before the auth secret was kept

        if (! $proven) {
            return response()->json(['items' => []]);
        }
        if (! $user->isActive() || ! $this->deviceStillApproved($subscription, $user)) {
            $subscription->delete();

            return response()->json(['items' => []]);
        }

        $notices = UserNotice::for($user)->where('id', '>', $subscription->last_notice_id)->orderBy('id')->limit(3)->get();
        $alerts = $user->isAdmin()
            ? AdminAlert::where('id', '>', $subscription->last_alert_id)->orderBy('id')->limit(3)->get()
            : collect();

        $items = $notices->map(fn (UserNotice $n) => array_filter(['title' => $n->title, 'body' => $n->body, 'url' => $n->url, 'tag' => $n->tag(), 'image' => $n->imageUrl(), 'button' => $n->button]))
            ->concat($alerts->map(fn (AdminAlert $a) => ['title' => $a->title, 'body' => $a->body, 'url' => $a->url, 'tag' => 'ds-a-'.$a->id]))
            ->values();

        if ($items->isNotEmpty()) {
            $subscription->update([
                'last_notice_id' => max($subscription->last_notice_id, (int) $notices->max('id')),
                'last_alert_id' => max($subscription->last_alert_id, (int) $alerts->max('id')),
                'last_used_at' => now(),
            ]);

            return response()->json(['items' => $items]);
        }

        // A second wake for something already shown: show the latest again quietly (same tag replaces it).
        $latest = UserNotice::for($user)->latest('id')->first();
        $again = $latest
            ? ['title' => $latest->title, 'body' => $latest->body, 'url' => $latest->url, 'tag' => $latest->tag()]
            : ($user->isAdmin() && ($alert = AdminAlert::latest('id')->first()) ? ['title' => $alert->title, 'body' => $alert->body, 'url' => $alert->url, 'tag' => 'ds-a-'.$alert->id] : null);

        return response()->json(['items' => $again ? [$again + ['again' => true]] : []]);
    }

    private function deviceStillApproved(PushSubscription $subscription, User $user): bool
    {
        if ($subscription->auth_hash === null) {
            return true; // saved before devices were checked (the session was checked instead); re-saved on the next app open
        }
        $slot = $subscription->slot_id === 0 ? $user : UserDevice::where('user_id', $user->id)->find($subscription->slot_id);
        if ($slot === null) {
            return false; // that extra device was removed
        }
        [$now, $then] = [$slot->device_bound_at, $subscription->slot_bound_at];

        return ($now === null && $then === null) || ($now !== null && $then !== null && $now->equalTo($then));
    }
}
