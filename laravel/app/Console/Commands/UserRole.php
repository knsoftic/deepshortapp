<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class UserRole extends Command
{
    protected $signature = 'deepshot:user {whatsapp : WhatsApp number} {action : admin | owner | user | suspend | activate}';

    protected $description = 'Make a user admin, a normal user, or suspend / re-activate the account';

    public function handle(): int
    {
        $user = User::findByWhatsapp($this->argument('whatsapp'));

        if ($user === null) {
            $this->error('User not found.');

            return self::FAILURE;
        }

        if ($this->argument('action') === 'owner') {
            $user->forceFill(['role' => 'admin', 'status' => 'active'])->save();
            \App\Support\Admins::setOwner($user);
            $this->info("{$user->name} ({$user->whatsapp}) is now the main admin.");

            return self::SUCCESS;
        }

        $changes = match ($this->argument('action')) {
            'admin' => ['role' => 'admin'],
            'user' => ['role' => 'user'],
            'suspend' => ['status' => 'suspended', 'session_key' => null],
            'activate' => ['status' => 'active'],
            default => null,
        };

        if ($changes === null) {
            $this->error('Action must be one of: admin, owner, user, suspend, activate.');

            return self::FAILURE;
        }

        $user->forceFill($changes)->save();
        $this->info("{$user->name} ({$user->whatsapp}): role={$user->role}, status={$user->status}");

        return self::SUCCESS;
    }
}
