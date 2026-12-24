<?php

namespace App\Http\Middleware;

use App\Security\Activity;
use App\Security\DeviceGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every signed-in request. The session survives only while:
 *  - it is the newest login on its device (one live session per device),
 *  - it comes from that approved device (the first one or an extra one),
 *  - the account is not suspended.
 */
class EnsureDeviceSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        if (! $user->isActive()) {
            return $this->kick($request, 'suspended', 'Your account has been suspended. Contact support.');
        }

        $slot = DeviceGuard::slot($user, $request);
        if ($slot === null) {
            return $this->kick($request, 'device_removed', 'This device was removed from your account.');
        }

        if (! DeviceGuard::sessionIsCurrent($slot, $request)) {
            return $this->kick($request, 'session_revoked', 'You were signed out because your account was signed in again.');
        }

        $device = DeviceGuard::verify($slot, $request);

        if ($device === 'cloned') {
            // The same device cookie is in use on two phones or browsers: end that device's sessions.
            $slot->forceFill(['session_key' => null])->save();
            $user->forceFill(['device_flags' => $user->device_flags + 1] + ($slot === $user ? ['session_key' => null] : []))->save();

            return $this->kick($request, 'device_cloned', 'This account was opened on another device, so you were signed out. Log in again on your own phone.');
        }

        if ($device !== 'ok') {
            return $this->kick($request, 'device_mismatch', 'This device is not authorised for your account.');
        }

        return $next($request);
    }

    private function kick(Request $request, string $event, string $message): Response
    {
        Activity::log($request, $event, $request->user());

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 401);
        }

        return redirect()->route('login')->with('warning', $message);
    }
}
