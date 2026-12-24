<?php

namespace App\Console\Commands;

use App\Models\DeviceChangeRequest;
use Illuminate\Console\Command;

class DeviceRequests extends Command
{
    protected $signature = 'deepshot:device-requests';

    protected $description = 'List pending device change requests';

    public function handle(): int
    {
        $requests = DeviceChangeRequest::with('user')->where('status', 'pending')->oldest()->get();

        if ($requests->isEmpty()) {
            $this->info('No pending device change requests.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'User', 'Current device', 'Requested device', 'IP', 'Requested'],
            $requests->map(fn ($r) => [
                $r->id,
                $r->user->email,
                $r->user->device_label ?? '-',
                $r->device_label,
                $r->ip_address,
                $r->created_at->diffForHumans(),
            ]),
        );

        $this->line('Approve with: php artisan deepshot:device-approve {ID}');

        return self::SUCCESS;
    }
}
