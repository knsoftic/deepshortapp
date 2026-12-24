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
 *  - it is the account's newest login (single active session),
 *  - it comes from the bound device,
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

        if (! DeviceGuard::sessionIsCurrent($user, $request)) {
            return $this->kick($request, 'session_revoked', 'You were signed out because your account was signed in again.');
        }

        $device = DeviceGuard::verify($user, $request);

        if ($device === 'cloned') {
            // The same device cookie is in use on two phones or browsers: end every session.
            $user->forceFill(['session_key' => null, 'device_flags' => $user->device_flags + 1])->save();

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
