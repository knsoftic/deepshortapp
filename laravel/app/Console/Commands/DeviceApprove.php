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

        // The old device's session dies on its next request (session key cleared).
        $request->user->forceFill([
            'device_hash' => $request->device_hash,
            'device_fp_hash' => $request->device_fp_hash,
            'device_label' => $request->device_label,
            'device_bound_at' => now(),
            'session_key' => null,
        ])->save();

        $request->update(['status' => 'approved', 'resolved_at' => now()]);

        $this->info("{$request->user->email} is now locked to: {$request->device_label}");

        return self::SUCCESS;
    }
}
