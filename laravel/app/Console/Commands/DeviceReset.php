<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class DeviceReset extends Command
{
    protected $signature = 'deepshot:device-reset {whatsapp : WhatsApp number}';

    protected $description = 'Unlink an account from its device; the next successful login binds the new device';

    public function handle(): int
    {
        $user = User::findByWhatsapp($this->argument('whatsapp'));

        if ($user === null) {
            $this->error('User not found.');

            return self::FAILURE;
        }

        $user->resetDevice();

        $this->info("Device lock cleared for {$user->name} ({$user->whatsapp}). The next login will bind a new device.");

        return self::SUCCESS;
    }
}
