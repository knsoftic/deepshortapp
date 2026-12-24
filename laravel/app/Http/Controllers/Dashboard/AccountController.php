<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Security\Activity;
use App\Security\DeviceGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();

        return view('pages.account', [
            'user' => $user,
            'deviceId' => DeviceGuard::shortId($user->device_hash),
            'subscription' => $user->activeSubscription(),
            'activities' => $user->loginActivities()->latest('id')->limit(10)->get(),
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('profile', [
            'name' => ['required', 'string', 'min:2', 'max:60', 'regex:/^[\pL\s.\'-]+$/u'],
        ]);

        $request->user()->update(['name' => trim($data['name'])]);

        return redirect()->route('account')->with('status', 'Profile updated.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('password', [
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'max:128', 'confirmed', 'different:current_password', Password::min(8)->letters()->mixedCase()->numbers()],
        ]);

        $user = $request->user();
        $user->forceFill([
            'password' => $data['password'],
            'password_changed_at' => now(),
        ])->save();

        // New session key: any other session that might exist is signed out.
        $request->session()->regenerate();
        DeviceGuard::startSession($user, $request);
        Activity::log($request, 'password_changed', $user);

        return redirect()->route('account')->with('status', 'Password changed.');
    }
}
