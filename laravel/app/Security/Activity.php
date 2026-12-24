<?php

namespace App\Security;

use App\Models\LoginActivity;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class Activity
{
    public static function log(Request $request, string $event, ?User $user = null, ?string $login = null): void
    {
        LoginActivity::create([
            'user_id' => $user?->getKey(),
            'login' => $login !== null ? Str::limit($login, 30, '') : $user?->whatsapp,
            'event' => $event,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'device_label' => DeviceGuard::label($request),
        ]);
    }
}
