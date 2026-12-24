<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class SubscriptionGrant extends Command
{
    protected $signature = 'deepshot:subscribe {email} {plan : weekly or monthly} {--note= : Payment reference}';

    protected $description = 'Activate or extend a subscription for a user';

    public function handle(): int
    {
        $user = User::where('email', strtolower($this->argument('email')))->first();
        $plan = $this->argument('plan');
        $days = config("deepshot.plans.{$plan}.days");

        if ($user === null || $days === null) {
            $this->error($user === null ? 'User not found.' : 'Plan must be one of: '.implode(', ', array_keys(config('deepshot.plans'))));

            return self::FAILURE;
        }

        // Extend from the end of the current plan, so paying early never loses days.
        $start = $user->activeSubscription()?->ends_at ?? now();

        $subscription = $user->subscriptions()->create([
            'plan' => $plan,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addDays($days),
            'status' => 'active',
            'note' => $this->option('note'),
        ]);

        $this->info("{$user->email}: {$subscription->planLabel()} plan active until {$subscription->ends_at->format('d M Y, h:i A')}");

        return self::SUCCESS;
    }
}
