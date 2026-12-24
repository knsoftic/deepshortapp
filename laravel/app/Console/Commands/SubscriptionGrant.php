<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Subscriptions;
use Illuminate\Console\Command;

class SubscriptionGrant extends Command
{
    protected $signature = 'deepshot:subscribe {whatsapp : WhatsApp number} {plan : weekly or monthly} {--note= : Payment reference}';

    protected $description = 'Activate or extend a subscription for a user';

    public function handle(): int
    {
        $user = User::findByWhatsapp($this->argument('whatsapp'));
        $plan = $this->argument('plan');

        if ($user === null) {
            $this->error('User not found.');

            return self::FAILURE;
        }

        if (config("deepshot.plans.{$plan}") === null) {
            $this->error('Plan must be one of: '.implode(', ', array_keys(config('deepshot.plans'))));

            return self::FAILURE;
        }

        $subscription = Subscriptions::grant($user, $plan, $this->option('note'));

        $this->info("{$user->name} ({$user->whatsapp}): {$subscription->planLabel()} plan active until {$subscription->ends_at->format('d M Y, h:i A')}");

        return self::SUCCESS;
    }
}
