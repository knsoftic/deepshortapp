<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\Activity;
use App\Security\DeviceGuard;
use App\Security\FormGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function show(Request $request): View
    {
        FormGuard::stamp($request);

        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        FormGuard::check($request);

        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:191'],
            'password' => ['required', 'string', 'max:128'],
        ]);

        $email = Str::lower($data['email']);
        $limits = $this->limits($email, $request->ip());

        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                Activity::log($request, 'locked', null, $email);
                $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

                throw ValidationException::withMessages([
                    'email' => "Too many attempts. Try again in {$minutes} minute(s).",
                ]);
            }
        }

        $user = User::where('email', $email)->first();

        // Always run one hash check so response time does not reveal whether the email exists.
        $valid = Hash::check($data['password'], $user?->password ?? $this->dummyHash());

        if ($user === null || ! $valid) {
            foreach ($limits as [$key]) {
                RateLimiter::hit($key, config('deepshot.login.decay_seconds'));
            }
            Activity::log($request, 'failed', $user, $email);

            throw ValidationException::withMessages(['email' => 'Email or password is incorrect.']);
        }

        if (! $user->isActive()) {
            Activity::log($request, 'suspended', $user);

            throw ValidationException::withMessages(['email' => 'This account has been suspended. Contact support.']);
        }

        if ($user->device_hash === null) {
            DeviceGuard::bind($user, $request);
            Activity::log($request, 'device_bound', $user);
        } elseif (! DeviceGuard::matches($user, $request)) {
            if (! DeviceGuard::canRecover($user, $request)) {
                Activity::log($request, 'blocked_device', $user);
                $request->session()->put('device_block', [
                    'user_id' => $user->getKey(),
                    'until' => now()->addMinutes(config('deepshot.device.block_window_minutes'))->timestamp,
                ]);

                return redirect()->route('device.locked');
            }

            DeviceGuard::bind($user, $request);
            Activity::log($request, 'device_recovered', $user);
        }

        foreach ($limits as [$key]) {
            RateLimiter::clear($key);
        }

        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => $data['password']])->save();
        }

        Auth::login($user);
        $request->session()->regenerate();
        DeviceGuard::startSession($user, $request);

        Activity::log($request, 'login', $user);

        return redirect()->intended(route('home'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user !== null) {
            Activity::log($request, 'logout', $user);
            $user->forceFill(['session_key' => null])->save();
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'You have been logged out.');
    }

    /** @return list<array{0: string, 1: int}> */
    private function limits(string $email, ?string $ip): array
    {
        $id = hash('sha256', $email);

        return [
            ["login:{$id}|{$ip}", config('deepshot.login.max_attempts')],
            ["login-acct:{$id}", config('deepshot.login.max_account_attempts')],
            ["login-ip:{$ip}", config('deepshot.login.max_ip_attempts')],
        ];
    }

    private function dummyHash(): string
    {
        return Cache::rememberForever('ds_dummy_hash', fn () => Hash::make(Str::random(32)));
    }
}
