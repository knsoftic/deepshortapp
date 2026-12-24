<?php

namespace App\Security;

use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Binds an account to its device and keeps exactly one live session per device.
 * The first device lives on the users row; extra devices an admin approved are
 * UserDevice rows with the same columns (a "slot"). Every check below works on a slot.
 *
 * - Device token: 64 random chars in an encrypted, HttpOnly cookie. The DB only
 *   stores an HMAC of it, so a database leak does not reveal usable tokens.
 * - Fingerprint: stable hardware/browser traits sent by the auth forms, stored
 *   as an HMAC. Used only to let the *same* device recover a lost cookie.
 * - Session key: rotated on every login; older sessions stop matching and are
 *   logged out by the EnsureDeviceSession middleware.
 */
class DeviceGuard
{
    public static function cookieName(): string
    {
        return config('deepshot.device.cookie');
    }

    public static function token(Request $request): ?string
    {
        $token = $request->cookie(self::cookieName());

        return is_string($token) && preg_match('/^[A-Za-z0-9]{64}$/', $token) ? $token : null;
    }

    public static function issue(): void
    {
        self::queue(Str::random(64));
    }

    private static function queue(string $token): void
    {
        Cookie::queue(cookie(
            name: self::cookieName(),
            value: $token,
            minutes: config('deepshot.device.cookie_minutes'),
            path: '/',
            domain: config('session.domain'),
            secure: (bool) config('session.secure'),
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        ));
    }

    public static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, config('app.key'));
    }

    public static function fingerprintHash(Request $request): ?string
    {
        $raw = $request->input('fp');

        if (! is_string($raw) || strlen($raw) < 20 || strlen($raw) > 4000) {
            return null;
        }

        return self::hash('fp|'.$raw);
    }

    public static function label(Request $request): string
    {
        $ua = (string) $request->userAgent();

        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS') => 'Firefox',
            str_contains($ua, 'CriOS') || str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Browser',
        };

        $os = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'Mac',
            str_contains($ua, 'CrOS') => 'ChromeOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Unknown OS',
        };

        return "{$browser} on {$os}";
    }

    /** Short code like "#A1B2" so two "Chrome on Windows" devices can be told apart. */
    public static function shortId(?string $hash): string
    {
        return $hash ? '#'.strtoupper(substr($hash, 0, 4)) : '';
    }

    public static function currentShortId(Request $request): string
    {
        $token = self::token($request);

        return $token ? self::shortId(self::hash($token)) : '';
    }

    /**
     * Does this request come from the device the account is bound to? (Used at login.)
     * A token that was copied to another browser and then replaced is not accepted.
     */
    public static function matches(User|UserDevice $user, Request $request): bool
    {
        $token = self::token($request);
        if ($token === null || $user->device_hash === null) {
            return false;
        }
        $hash = self::hash($token);

        if ($user->device_next_hash !== null && hash_equals($user->device_next_hash, $hash)) {
            self::promote($user, $hash);

            return true;
        }

        return hash_equals($user->device_hash, $hash);
    }

    /**
     * Checks the device on every signed-in request and keeps changing its token.
     *
     * Every few minutes the bound browser is given a new token. Once it uses the new
     * token, the old one is dead. If the old token shows up again later, the device
     * cookie was copied to a second phone or browser: both are signed out and the
     * account is flagged for the admin. Returns 'ok', 'mismatch' or 'cloned'.
     */
    public static function verify(User|UserDevice $user, Request $request): string
    {
        $token = self::token($request);
        if ($token === null || $user->device_hash === null) {
            return 'mismatch';
        }
        $hash = self::hash($token);

        if ($user->device_next_hash !== null && hash_equals($user->device_next_hash, $hash)) {
            self::promote($user, $hash);

            return 'ok';
        }

        if (hash_equals($user->device_hash, $hash)) {
            self::rotate($user, $request, $token);

            return 'ok';
        }

        // An older token is fine only for a request that was already on its way when the token changed.
        if ($user->device_prev_hash !== null && hash_equals($user->device_prev_hash, $hash)) {
            $changed = $user->device_rotated_at;
            $grace = now()->subSeconds((int) config('deepshot.device.grace_seconds'));

            return $changed !== null && $changed->gt($grace) ? 'ok' : 'cloned';
        }

        return 'mismatch';
    }

    /** The browser proved it holds the new token: it becomes the only valid one. */
    private static function promote(User|UserDevice $user, string $hash): void
    {
        $user->forceFill([
            'device_prev_hash' => $user->device_hash,
            'device_hash' => $hash,
            'device_next_hash' => null,
            'device_rotation_ip' => null,
            'device_rotated_at' => now(),
        ])->save();
    }

    private static function rotate(User|UserDevice $user, Request $request, string $token): void
    {
        // The next token is derived from the current one with the app key, so the same
        // value can be sent again if the first reply was lost on a weak mobile network.
        $next = substr(hash_hmac('sha256', 'next|'.$user->getMorphClass().$user->getKey().'|'.$token, (string) config('app.key')), 0, 64);

        if ($user->device_next_hash === null) {
            $last = $user->device_rotated_at ?? $user->device_bound_at;
            if ($last !== null && $last->gt(now()->subMinutes((int) config('deepshot.device.rotate_minutes')))) {
                return;
            }
            $user->forceFill([
                'device_next_hash' => self::hash($next),
                'device_rotation_ip' => $request->ip(),
                'device_rotated_at' => now(),
            ])->save();
            self::queue($next);

            return;
        }

        // Not confirmed yet: send it again, but only to the same network, or after a few minutes.
        if ($request->ip() === $user->device_rotation_ip || $user->device_rotated_at?->lt(now()->subMinutes(5))) {
            self::queue($next);
        }
    }

    /** Same physical device whose cookie was lost (stable fingerprint matches). */
    public static function canRecover(User|UserDevice $user, Request $request): bool
    {
        if (! config('deepshot.device.fingerprint_recovery') || $user->device_fp_hash === null) {
            return false;
        }

        $fp = self::fingerprintHash($request);

        return $fp !== null && self::token($request) !== null && hash_equals($user->device_fp_hash, $fp);
    }

    public static function bind(User|UserDevice $user, Request $request): void
    {
        $user->forceFill([
            'device_hash' => self::hash(self::token($request)),
            'device_fp_hash' => self::fingerprintHash($request) ?? $user->device_fp_hash,
            'device_label' => self::label($request),
            'device_bound_at' => now(),
            'device_next_hash' => null,
            'device_prev_hash' => null,
            'device_rotation_ip' => null,
            'device_rotated_at' => now(),
        ])->save();
    }

    /**
     * Rotate the session key: this session becomes the only valid one.
     * Older sessions are kept until their next request so EnsureDeviceSession
     * can tell that user why they were signed out, then they are destroyed.
     */
    public static function startSession(User $user, Request $request, User|UserDevice|null $slot = null): void
    {
        $slot ??= $user;
        $key = Str::random(64);
        $request->session()->put('ds_key', $key);
        $request->session()->put('ds_slot', $slot instanceof UserDevice ? $slot->id : 0);

        if ($slot instanceof UserDevice) {
            $slot->forceFill(['session_key' => self::hash($key), 'last_used_at' => now()])->save();
        }

        $user->forceFill([
            'session_key' => $slot instanceof UserDevice ? $user->session_key : self::hash($key),
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();
    }

    public static function sessionIsCurrent(User|UserDevice $user, Request $request): bool
    {
        $key = $request->session()->get('ds_key');

        return is_string($key)
            && $user->session_key !== null
            && hash_equals($user->session_key, self::hash($key));
    }

    /** The slot this signed-in session belongs to; null when that extra device was removed. */
    public static function slot(User $user, Request $request): User|UserDevice|null
    {
        $id = (int) $request->session()->get('ds_slot', 0);

        return $id === 0 ? $user : UserDevice::where('user_id', $user->getKey())->find($id);
    }

    /**
     * Which slot this login comes from: an approved extra device, the first device
     * (binding it if the account has none yet), or the same device whose cookie was
     * lost. Null means a new device: the login is blocked until an admin approves it.
     *
     * @return array{0: User|UserDevice, 1: string}|null slot and activity event ('' for none)
     */
    public static function loginSlot(User $user, Request $request): ?array
    {
        $extras = $user->extraDevices()->get();

        foreach ($extras as $device) {
            if (self::matches($device, $request)) {
                return [$device, ''];
            }
        }

        if ($user->device_hash === null) {
            self::bind($user, $request);

            return [$user, 'device_bound'];
        }

        if (self::matches($user, $request)) {
            return [$user, ''];
        }

        foreach ([$user, ...$extras] as $slot) {
            if (self::canRecover($slot, $request)) {
                self::bind($slot, $request);

                return [$slot, 'device_recovered'];
            }
        }

        return null;
    }

    /**
     * Most devices one account may use (Site settings → Devices; .env values are the fallback).
     * It is only an upper limit: every device after the first needs an admin's approval.
     */
    public static function maxDevices(?User $user = null): int
    {
        $admin = $user !== null && $user->isAdmin();
        $stored = (int) \App\Support\Settings::raw($admin ? 'device.max_admin' : 'device.max_user');
        $limit = $stored > 0 ? $stored : ($admin
            ? config('deepshot.device.admin_max_devices', 5)
            : config('deepshot.device.max_devices', 2));

        return max(1, min(20, (int) $limit));
    }

    /** First device (if linked) plus approved extra devices. */
    public static function deviceCount(User $user): int
    {
        return ($user->device_hash !== null ? 1 : 0) + $user->extraDevices()->count();
    }
}
