<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Template;
use App\Models\User;
use InvalidArgumentException;

/**
 * Who may use which template.
 * Everyone has the Free plan; a paid plan adds the templates the admin linked to it.
 */
class Subscriptions
{
    /** @var array<int, array> plan ids per user for this request */
    private static array $plans = [];

    public static function forget(): void
    {
        self::$plans = [];
    }

    /** Activate or extend a paid plan. Extends from the end of the current plan, so paying early never loses days. */
    public static function grant(User $user, Plan $plan, ?string $note = null): Subscription
    {
        if ($plan->is_free || $plan->days < 1) {
            throw new InvalidArgumentException('The Free plan is given to everyone and cannot be granted.');
        }

        // Paying again for the same plan adds days to it; a different plan starts now.
        $current = $user->subscriptions()->where("plan_id", $plan->id)->where("status", "active")->where("ends_at", ">", now())->orderByDesc("ends_at")->first();
        $start = $current?->ends_at ?? now();

        self::forget();

        return $user->subscriptions()->create([
            'plan' => $plan->slug,
            'plan_id' => $plan->id,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addDays($plan->days),
            'status' => 'active',
            'note' => $note,
        ]);
    }

    /** Longest timed access an admin can give at once (minutes): one year. */
    public const MAX_TIMED_MINUTES = 525_600;

    /**
     * Limited-time access given by an admin: any paid plan for some minutes, hours or days.
     * Like a payment, time on the same plan is added after the current end.
     */
    public static function grantFor(User $user, Plan $plan, int $minutes, ?string $note = null): Subscription
    {
        if ($plan->is_free) {
            throw new InvalidArgumentException('The Free plan is given to everyone and cannot be granted.');
        }
        $minutes = max(1, min(self::MAX_TIMED_MINUTES, $minutes));
        $current = $user->subscriptions()->where('plan_id', $plan->id)->where('status', 'active')->where('ends_at', '>', now())->orderByDesc('ends_at')->first();
        $start = $current?->ends_at ?? now();

        self::forget();

        return $user->subscriptions()->create([
            'plan' => $plan->slug,
            'plan_id' => $plan->id,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addMinutes($minutes),
            'status' => 'active',
            'note' => mb_substr(trim('Limited access · '.self::lengthLabel($minutes).($note ? ' · '.$note : '')), 0, 255),
        ]);
    }

    /** 90 → "1 hour 30 minutes", 1440 → "1 day", 10080 → "1 week". */
    public static function lengthLabel(int $minutes): string
    {
        $plural = fn (int $n, string $word) => $n.' '.$word.($n === 1 ? '' : 's');
        if ($minutes % 10080 === 0) {
            return $plural(intdiv($minutes, 10080), 'week');
        }
        if ($minutes % 1440 === 0) {
            return $plural(intdiv($minutes, 1440), 'day');
        }
        if ($minutes >= 60) {
            return trim($plural(intdiv($minutes, 60), 'hour').($minutes % 60 ? ' '.$plural($minutes % 60, 'minute') : ''));
        }

        return $plural($minutes, 'minute');
    }

    public static function cancel(User $user): int
    {
        self::forget();

        return $user->subscriptions()
            ->where('status', 'active')
            ->where('ends_at', '>', now())
            ->update(['status' => 'cancelled']);
    }

    /** Ids of every plan the user has right now: the Free plan plus any paid plan still running. */
    public static function planIds(User $user): array
    {
        return self::$plans[$user->id] ??= array_values(array_unique(array_merge(
            Plan::where('is_free', true)->pluck('id')->all(),
            $user->subscriptions()
                ->where('status', 'active')
                ->where('starts_at', '<=', now())
                ->where('ends_at', '>', now())
                ->whereNotNull('plan_id')
                ->pluck('plan_id')->all(),
        )));
    }

    /** Main-template ids this user may use. */
    public static function templateIds(User $user): array
    {
        return \DB::table('plan_template')->whereIn('plan_id', self::planIds($user))->distinct()->pluck('template_id')->all();
    }

    public static function canUse(User $user, Template $template): bool
    {
        return $user->isAdmin() || in_array($template->root()->id, self::templateIds($user), true);
    }

    /**
     * Watermark only when every plan that gives this user the template asks for one
     * (a free template used by someone on a paid plan is clean).
     */
    public static function watermarked(User $user, Template $template): bool
    {
        if ($user->isAdmin()) {
            return false;
        }

        $plans = Plan::whereIn('id', self::planIds($user))
            ->whereHas('templates', fn ($q) => $q->whereKey($template->root()->id))
            ->pluck('watermark');

        return $plans->isEmpty() || $plans->every(fn ($w) => (bool) $w);
    }

    /**
     * For template cards: which ones this user has, and which are free for everyone.
     *
     * @return array{unlocked: ?array, freeIds: array}
     */
    public static function badges(User $user): array
    {
        return [
            'unlocked' => $user->isAdmin() ? null : self::templateIds($user),
            'freeIds' => \DB::table('plan_template')->join('plans', 'plans.id', '=', 'plan_template.plan_id')->where('plans.is_free', true)->pluck('template_id')->all(),
        ];
    }

    /** Paid plans that include this template, cheapest first (shown on a locked template). */
    public static function plansWith(Template $template)
    {
        return Plan::forSale()->whereHas('templates', fn ($q) => $q->whereKey($template->root()->id))->get()->sortBy('price')->values();
    }
}
