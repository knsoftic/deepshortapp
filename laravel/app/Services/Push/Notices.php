<?php

namespace App\Services\Push;

use App\Models\PushSubscription;
use App\Models\User;
use App\Models\UserNotice;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Notifications for users. Each one is saved (the in-app list shows it), then the phones
 * that turned notifications on are woken in batches of 25. The phone then fetches the text
 * from us, so no message text passes through Google's or Apple's push service.
 */
class Notices
{
    private const BATCH = 25;

    /** A notification for one user. Never throws: it must not break what the admin or user was doing. */
    public static function toUser(User $user, string $kind, string $title, string $body, string $url): ?UserNotice
    {
        try {
            $notice = UserNotice::create(self::clean([
                'user_id' => $user->id,
                'audience' => 'user',
                'kind' => $kind,
                'title' => $title,
                'body' => $body,
                'url' => $url,
                'phones' => PushSubscription::where('user_id', $user->id)->count(),
            ]));
        } catch (Throwable) {
            return null;
        }

        if ($notice->phones === 0) {
            $notice->update(['done_at' => now()]);
        } else {
            defer(fn () => self::deliver(20));
        }

        return $notice;
    }

    /**
     * An admin's notification: to everyone, users with a paid plan, users without one,
     * the users of one plan, or one person ($extra['user_id']). $extra may hold
     * style, details, image, button, popup, expires_at and plan_id.
     */
    public static function broadcast(User $admin, string $audience, string $title, string $body, string $url, array $extra = []): UserNotice
    {
        $data = self::clean([
            'audience' => $audience,
            'kind' => 'promo',
            'title' => $title,
            'body' => $body,
            'url' => $url,
            'sent_by' => $admin->id,
        ] + array_intersect_key($extra, array_flip(['user_id', 'plan_id', 'style', 'details', 'image', 'button', 'popup', 'expires_at'])));

        $notice = new UserNotice($data);
        $notice->phones = self::phones($notice)->count();
        $notice->save();

        defer(fn () => self::deliver(25));

        return $notice;
    }

    /** Phones that get a notice (or would get one for a group). */
    public static function phones(UserNotice|string $target): Builder
    {
        if ($target instanceof UserNotice && $target->user_id !== null) {
            return PushSubscription::where('user_id', $target->user_id);
        }
        $audience = $target instanceof UserNotice ? $target->audience : $target;
        $planId = $target instanceof UserNotice ? $target->plan_id : null;
        $active = fn ($s) => $s->where('status', 'active')->where('ends_at', '>', now());

        return PushSubscription::whereHas('user', function ($user) use ($audience, $active, $planId) {
            $user->where('status', 'active');
            if ($audience === 'paid') {
                $user->whereHas('subscriptions', $active);
            } elseif ($audience === 'free') {
                $user->whereDoesntHave('subscriptions', $active);
            } elseif ($audience === 'plan') {
                $user->whereHas('subscriptions', fn ($s) => $active($s)->where('plan_id', $planId ?? 0));
            }
        });
    }

    /**
     * Wakes phones for notices that are not finished, oldest first, for up to $seconds.
     * Runs right after a notice is made and every minute from the scheduler, which
     * finishes big sends. A lock makes sure two runs never wake the same phone twice.
     */
    public static function deliver(int $seconds): void
    {
        Cache::lock('push-delivery', $seconds + 60)->get(function () use ($seconds) {
            $until = microtime(true) + $seconds;

            while (microtime(true) < $until) {
                $notice = UserNotice::whereNull('done_at')->orderBy('id')->first();
                if ($notice === null) {
                    return;
                }
                if ($notice->created_at?->lt(now()->subDay())) {
                    $notice->update(['done_at' => now()]); // too old to wake phones for now

                    continue;
                }

                $batch = self::phones($notice)->where('id', '>', $notice->progress_id)->orderBy('id')->limit(self::BATCH)->get();
                if ($batch->isEmpty()) {
                    $notice->update(['done_at' => now()]);

                    continue;
                }

                $woken = WebPush::wakeMany($batch);
                $notice->update(['progress_id' => $batch->max('id'), 'woken' => $notice->woken + $woken]);
            }
        });
    }

    /** Daily: tell users whose plan ends tomorrow or in 3 days (once each). */
    public static function planReminders(): int
    {
        $sent = 0;
        $brand = Settings::get('brand.name') ?: 'Deep Shot';

        foreach ([1, 3] as $days) {
            $subscriptions = \App\Models\Subscription::with('user', 'planModel')
                ->where('status', 'active')
                ->whereBetween('ends_at', [now()->addDays($days - 1)->addMinute(), now()->addDays($days)])
                ->get();

            foreach ($subscriptions as $subscription) {
                $user = $subscription->user;
                if ($user === null || ! $user->isActive() || $user->activeSubscription()?->ends_at?->gt($subscription->ends_at)) {
                    continue; // renewed already
                }
                if (UserNotice::where('user_id', $user->id)->where('kind', 'plan')->where('created_at', '>', now()->subHours(20))->exists()) {
                    continue;
                }
                $plan = $subscription->planLabel();
                self::toUser($user, 'plan', $days === 1 ? 'Your plan ends tomorrow' : 'Your plan ends in 3 days',
                    "{$plan} plan ends on {$subscription->ends_at->format('d M')}. Renew to keep using all {$brand} features.", route('plans', [], false));
                $sent++;
            }
        }

        return $sent;
    }

    /** Keeps the table small: notices older than 90 days are removed. */
    public static function prune(): int
    {
        return UserNotice::where('created_at', '<', now()->subDays(90))->delete();
    }

    private static function clean(array $data): array
    {
        foreach (['title' => 80, 'body' => 240, 'url' => 255, 'button' => 30] as $field => $max) {
            if ($field === 'button' && ! isset($data[$field])) {
                continue;
            }
            $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($data[$field] ?? '')) ?? '';
            $data[$field] = mb_substr(trim($text), 0, $max);
        }
        if (isset($data['details'])) {
            // Long text keeps its line breaks, nothing else invisible
            $data['details'] = mb_substr(trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', str_replace("\r", '', (string) $data['details'])) ?? ''), 0, 2000) ?: null;
        }

        return $data;
    }
}
