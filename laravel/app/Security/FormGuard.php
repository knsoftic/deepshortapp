<?php

namespace App\Security;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Bot traps for the public auth forms: honeypot, minimum fill time, device cookie. */
class FormGuard
{
    public static function stamp(Request $request): void
    {
        $request->session()->put('form_ts', microtime(true));
    }

    public static function check(Request $request): void
    {
        $started = $request->session()->get('form_ts');
        $tooFast = ! is_float($started) || microtime(true) - $started < config('deepshot.login.min_form_seconds');

        if (filled($request->input('ds_hp')) || $tooFast) {
            throw ValidationException::withMessages(['whatsapp' => 'Please wait a moment and try again.']);
        }

        if (DeviceGuard::token($request) === null) {
            throw ValidationException::withMessages(['whatsapp' => 'Please enable cookies and reload the page.']);
        }
    }
}
