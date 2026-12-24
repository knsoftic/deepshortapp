<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class DeviceReset extends Command
{
    protected $signature = 'deepshot:device-reset {email}';

    protected $description = 'Unlink an account from its device; the next successful login binds the new device';

    public function handle(): int
    {
        $user = User::where('email', strtolower($this->argument('email')))->first();

        if ($user === null) {
            $this->error('User not found.');

            return self::FAILURE;
        }

        $user->resetDevice();

        $this->info("Device lock cleared for {$user->email}. The next login will bind a new device.");

        return self::SUCCESS;
    }
}
