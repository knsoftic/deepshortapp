<?php

namespace App\Security;

use App\Models\LoginActivity;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class Activity
{
    public static function log(Request $request, string $event, ?User $user = null, ?string $email = null): void
    {
        LoginActivity::create([
            'user_id' => $user?->getKey(),
            'email' => $email !== null ? Str::limit(Str::lower($email), 188, '') : $user?->email,
            'event' => $event,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'device_label' => DeviceGuard::label($request),
        ]);
    }
}
