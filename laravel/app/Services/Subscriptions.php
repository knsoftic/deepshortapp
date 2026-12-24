<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\User;
use InvalidArgumentException;

class Subscriptions
{
    /** Activate or extend a plan. Extends from the end of the current plan, so paying early never loses days. */
    public static function grant(User $user, string $plan, ?string $note = null): Subscription
    {
        $days = config("deepshot.plans.{$plan}.days");

        if ($days === null) {
            throw new InvalidArgumentException('Unknown plan: '.$plan);
        }

        $start = $user->activeSubscription()?->ends_at ?? now();

        return $user->subscriptions()->create([
            'plan' => $plan,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addDays($days),
            'status' => 'active',
            'note' => $note,
        ]);
    }

    public static function cancel(User $user): int
    {
        return $user->subscriptions()
            ->where('status', 'active')
            ->where('ends_at', '>', now())
            ->update(['status' => 'cancelled']);
    }
}
