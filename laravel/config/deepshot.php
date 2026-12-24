<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Device lock
    |--------------------------------------------------------------------------
    |
    | Every browser gets a random, encrypted, HttpOnly device cookie. An account
    | is bound to the first device it is used on and refuses every other one
    | until an admin approves a device change.
    |
    | fingerprint_recovery lets the *same* device re-bind automatically when its
    | cookie was cleared (or on iOS, when the installed app has its own storage),
    | as long as the stable hardware fingerprint matches what was bound.
    |
    */

    'device' => [
        'cookie' => 'ds_device',
        'cookie_minutes' => 60 * 24 * 365 * 5,
        'fingerprint_recovery' => (bool) env('DS_FINGERPRINT_RECOVERY', true),
        'block_window_minutes' => 15,
    ],

    /*
    |--------------------------------------------------------------------------
    | Login protection
    |--------------------------------------------------------------------------
    */

    'login' => [
        'max_attempts' => 5,         // per email + IP
        'max_account_attempts' => 10, // per email, from any IP
        'max_ip_attempts' => 25,     // per IP, any email
        'decay_seconds' => 900,
        'min_form_seconds' => 1,     // bots submit faster than humans
    ],

    /*
    |--------------------------------------------------------------------------
    | Subscription plans
    |--------------------------------------------------------------------------
    */

    'plans' => [
        'weekly' => ['label' => 'Weekly', 'days' => 7],
        'monthly' => ['label' => 'Monthly', 'days' => 30],
    ],

    /*
    |--------------------------------------------------------------------------
    | Template categories (shown on Home and Templates)
    |--------------------------------------------------------------------------
    */

    'categories' => [
        ['key' => 'birthday', 'label' => 'Birthday', 'icon' => 'cake', 'tone' => 'pink'],
        ['key' => 'eid', 'label' => 'Eid', 'icon' => 'moon', 'tone' => 'green'],
        ['key' => 'wedding', 'label' => 'Wedding', 'icon' => 'heart', 'tone' => 'red'],
        ['key' => 'quotes', 'label' => 'Quotes', 'icon' => 'quote', 'tone' => 'violet'],
        ['key' => 'business', 'label' => 'Business', 'icon' => 'briefcase', 'tone' => 'blue'],
        ['key' => 'wishes', 'label' => 'Wishes', 'icon' => 'sparkle', 'tone' => 'amber'],
    ],

];
