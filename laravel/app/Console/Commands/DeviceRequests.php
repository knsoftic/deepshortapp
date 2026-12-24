<?php

namespace App\Console\Commands;

use App\Models\DeviceChangeRequest;
use App\Security\DeviceGuard;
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
                $r->user->whatsapp,
                trim(($r->user->device_label ?? '-').' '.DeviceGuard::shortId($r->user->device_hash)),
                trim($r->device_label.' '.DeviceGuard::shortId($r->device_hash)),
                $r->ip_address,
                $r->created_at->diffForHumans(),
            ]),
        );

        $this->line('Approve with: php artisan deepshot:device-approve {ID}');

        return self::SUCCESS;
    }
}
