<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\Activity;
use App\Security\DeviceGuard;
use App\Security\FormGuard;
use App\Support\Phone;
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
            'whatsapp' => ['required', 'string', 'max:25'],
            'password' => ['required', 'string', 'max:128'],
        ]);

        $number = Phone::normalize($data['whatsapp']);
        if ($number === null) {
            throw ValidationException::withMessages(['whatsapp' => 'Enter a valid WhatsApp number, for example 0300 1234567.']);
        }

        $limits = $this->limits($number, $request->ip());

        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                Activity::log($request, 'locked', null, $number);
                $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

                throw ValidationException::withMessages([
                    'whatsapp' => "Too many attempts. Try again in {$minutes} minute(s).",
                ]);
            }
        }

        $user = User::where('whatsapp', $number)->first();

        // Always run one hash check so response time does not reveal whether the number has an account.
        $valid = Hash::check($data['password'], $user?->password ?? $this->dummyHash());

        if ($user === null || ! $valid) {
            foreach ($limits as [$key]) {
                RateLimiter::hit($key, config('deepshot.login.decay_seconds'));
            }
            Activity::log($request, 'failed', $user, $number);

            throw ValidationException::withMessages(['whatsapp' => 'WhatsApp number or password is incorrect.']);
        }

        if (! $user->isActive()) {
            Activity::log($request, 'suspended', $user);

            throw ValidationException::withMessages(['whatsapp' => 'This account has been suspended. Contact support.']);
        }

        $found = DeviceGuard::loginSlot($user, $request);

        if ($found === null) {
            Activity::log($request, 'blocked_device', $user);
            $request->session()->put('device_block', [
                'user_id' => $user->getKey(),
                'until' => now()->addMinutes(config('deepshot.device.block_window_minutes'))->timestamp,
            ]);

            return redirect()->route('device.locked');
        }

        [$slot, $event] = $found;
        if ($event !== '') {
            Activity::log($request, $event, $user);
        }

        foreach ($limits as [$key]) {
            RateLimiter::clear($key);
        }

        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => $data['password']])->save();
        }

        Auth::login($user);
        $request->session()->regenerate();
        DeviceGuard::startSession($user, $request, $slot);

        Activity::log($request, 'login', $user);

        return redirect()->intended(route('home'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user !== null) {
            Activity::log($request, 'logout', $user);
            $slot = DeviceGuard::slot($user, $request);
            $slot?->forceFill(['session_key' => null])->save();
            // No more notifications for this account on this device until it signs in again
            \App\Models\PushSubscription::where('user_id', $user->id)->where('slot_id', $slot instanceof \App\Models\UserDevice ? $slot->id : 0)->delete();
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'You have been logged out.');
    }

    /** @return list<array{0: string, 1: int}> */
    private function limits(string $number, ?string $ip): array
    {
        $id = hash('sha256', $number);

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
