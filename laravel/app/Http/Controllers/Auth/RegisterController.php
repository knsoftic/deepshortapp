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
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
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
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Too many accounts created from this network. Try again later.',
            ]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60', 'regex:/^[\pL\s.\'-]+$/u'],
            'email' => ['required', 'string', 'email:rfc', 'max:191', 'unique:users,email'],
            'password' => ['required', 'string', 'max:128', 'confirmed', Password::min(8)->letters()->mixedCase()->numbers()],
        ]);

        RateLimiter::hit($key, 3600);

        $user = User::create([
            'name' => trim($data['name']),
            'email' => Str::lower($data['email']),
            'password' => $data['password'],
        ]);

        DeviceGuard::bind($user, $request);

        Auth::login($user);
        $request->session()->regenerate();
        DeviceGuard::startSession($user, $request);

        Activity::log($request, 'registered', $user);

        return redirect()->route('home')->with('status', 'Welcome to Deep Shot! Your account is now locked to this device.');
    }
}
