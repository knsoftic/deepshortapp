<?php

namespace App\Http\Middleware;

use App\Security\DeviceGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Gives every browser a long-lived device cookie on its first visit. */
class AssignDeviceToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if (DeviceGuard::token($request) === null) {
            DeviceGuard::issue();
        }

        return $next($request);
    }
}
