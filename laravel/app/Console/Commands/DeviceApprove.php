<?php

namespace App\Console\Commands;

use App\Models\DeviceChangeRequest;
use Illuminate\Console\Command;

class DeviceApprove extends Command
{
    protected $signature = 'deepshot:device-approve {id : Request ID from deepshot:device-requests}';

    protected $description = 'Move an account to the device in a pending change request';

    public function handle(): int
    {
        $request = DeviceChangeRequest::with('user')->where('status', 'pending')->find($this->argument('id'));

        if ($request === null) {
            $this->error('No pending request with that ID.');

            return self::FAILURE;
        }

        $request->approve();

        $this->info("{$request->user->email} is now locked to: {$request->device_label}");

        return self::SUCCESS;
    }
}
