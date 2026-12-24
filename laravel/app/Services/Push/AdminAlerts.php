<?php

namespace App\Services\Push;

use App\Models\AdminAlert;
use App\Models\PushSubscription;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Something an admin should know about: saved for the admin bell, then every admin
 * phone that turned notifications on is woken up after the reply has been sent.
 */
class AdminAlerts
{
    public const TYPES = [
        'chat' => 'Chat messages',
        'payment' => 'Payments',
        'device' => 'Device requests',
        'signup' => 'New sign-ups',
        'admin' => 'Admin changes',
        'security' => 'Security',
    ];

    public static function send(string $type, string $title, string $body, string $url): void
    {
        try {
            AdminAlert::create([
                'type' => $type,
                'title' => mb_substr($title, 0, 120),
                'body' => mb_substr($body, 0, 255),
                'url' => mb_substr($url, 0, 255),
            ]);
        } catch (Throwable) {
            return; // alerts must never break the user's action
        }

        defer(function () {
            $subscriptions = PushSubscription::whereHas('user', fn ($q) => $q->where('role', 'admin')->where('status', 'active'))->get();
            foreach ($subscriptions as $subscription) {
                try {
                    WebPush::wake($subscription);
                } catch (Throwable) {
                    // one broken phone must not stop the others
                }
            }
        });
    }
}
