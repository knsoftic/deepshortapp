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
    | The device token changes every rotate_minutes. If an old token is used after
    | that (plus grace_seconds for requests already on their way), the cookie was
    | copied to another device: every session ends and the account is flagged.
    |
    | fingerprint_recovery (off by default) lets a device whose cookie was cleared
    | re-bind when its fingerprint matches. Phones of the same model can share a
    | fingerprint, so keep it off to stop accounts being shared between friends.
    |
    */

    'device' => [
        'cookie' => 'ds_device',
        'cookie_minutes' => 60 * 24 * 365 * 5,
        'fingerprint_recovery' => (bool) env('DS_DEVICE_RECOVERY', false),
        'block_window_minutes' => 15,
        'rotate_minutes' => 15,
        'grace_seconds' => 90,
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

    // Categories, site texts and themes are managed in the admin panel (database).

];
