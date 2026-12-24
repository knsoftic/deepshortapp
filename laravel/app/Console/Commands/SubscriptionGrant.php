<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Subscriptions;
use Illuminate\Console\Command;

class SubscriptionGrant extends Command
{
    protected $signature = 'deepshot:subscribe {whatsapp : WhatsApp number} {plan : Plan name or slug, e.g. monthly} {--note= : Payment reference}';

    protected $description = 'Activate or extend a subscription for a user';

    public function handle(): int
    {
        $user = User::findByWhatsapp($this->argument('whatsapp'));
        $plan = $this->argument('plan');

        if ($user === null) {
            $this->error('User not found.');

            return self::FAILURE;
        }

        $plan = \App\Models\Plan::where('is_free', false)->where(fn ($q) => $q->where('slug', $plan)->orWhere('name', $plan))->first();
        if ($plan === null) {
            $this->error('Plan must be one of: '.\App\Models\Plan::where('is_free', false)->pluck('slug')->implode(', '));

            return self::FAILURE;
        }

        $subscription = Subscriptions::grant($user, $plan, $this->option('note'));

        $this->info("{$user->name} ({$user->whatsapp}): {$subscription->planLabel()} plan active until {$subscription->ends_at->format('d M Y, h:i A')}");

        return self::SUCCESS;
    }
}
