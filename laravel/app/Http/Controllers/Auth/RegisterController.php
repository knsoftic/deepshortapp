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
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisterController extends Controller
{
    public function show(Request $request): View
    {
        FormGuard::stamp($request);

        return view('auth.register');
    }

    public function store(Request $request): RedirectResponse
    {
        FormGuard::check($request);

        $key = 'register:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 20)) { // mobile networks share one IP between many people
            throw ValidationException::withMessages([
                'whatsapp' => 'Too many accounts created from this network. Try again later.',
            ]);
        }

        $request->merge(['whatsapp' => Phone::normalize($request->input('whatsapp')) ?? $request->input('whatsapp')]);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60', 'regex:/^[\pL\s.\'-]+$/u'],
            'whatsapp' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/', 'unique:users,whatsapp'],
            'password' => ['required', 'string', 'max:128', 'confirmed', Password::min(8)->letters()->mixedCase()->numbers()],
        ], [
            'whatsapp.regex' => 'Enter a valid WhatsApp number, for example 0300 1234567.',
            'whatsapp.unique' => 'An account already uses this WhatsApp number. Log in instead.',
        ]);

        RateLimiter::hit($key, 3600);

        $user = User::create([
            'name' => trim($data['name']),
            'whatsapp' => $data['whatsapp'],
            'password' => $data['password'],
        ]);

        DeviceGuard::bind($user, $request);

        Auth::login($user);
        $request->session()->regenerate();
        DeviceGuard::startSession($user, $request);

        Activity::log($request, 'registered', $user);
        \App\Services\Push\AdminAlerts::send('signup', 'New sign-up', $user->name.' · '.\App\Support\Phone::display($user->whatsapp), route('admin.users.show', $user, false));

        return redirect()->route('home')->with('status', 'Welcome to Deep Shot! Your account is now locked to this device.');
    }
}
