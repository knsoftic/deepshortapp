<?php

namespace App\Services\Push;

use App\Models\PushSubscription;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Web Push without extra packages: an empty "wake up" push signed with VAPID (ES256).
 * The service worker then asks our server what happened and shows the notification,
 * so no message text ever passes through the push service.
 */
class WebPush
{
    private static ?array $keys = null;

    /** Forget the keys kept in memory (tests start with an empty database). */
    public static function forget(): void
    {
        self::$keys = null;
    }

    /** Public key for the browser (base64url of the uncompressed P-256 point). */
    public static function publicKey(): string
    {
        return self::keys()['public'];
    }

    /**
     * Only the real push services of Chrome/Android, Safari/iPhone, Firefox and Edge.
     * Anything else is refused, so nobody can make our server send requests to other places.
     */
    public static function allowedEndpoint(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');

        return ($parts['scheme'] ?? '') === 'https'
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])
            && preg_match('/^(fcm\.googleapis\.com|android\.googleapis\.com|updates\.push\.services\.mozilla\.com|push\.services\.mozilla\.com|web\.push\.apple\.com|[a-z0-9-]+\.push\.apple\.com|[a-z0-9-]+\.notify\.windows\.com)$/', $host) === 1;
    }

    /** Wakes many browsers at once (in parallel). Returns how many the push services accepted. */
    public static function wakeMany(Collection $subscriptions): int
    {
        $valid = $subscriptions->filter(fn (PushSubscription $s) => self::allowedEndpoint($s->endpoint));
        $subscriptions->reject(fn (PushSubscription $s) => self::allowedEndpoint($s->endpoint))->each->delete();
        if ($valid->isEmpty()) {
            return 0;
        }

        $tokens = [];
        $responses = Http::pool(function (Pool $pool) use ($valid, &$tokens) {
            foreach ($valid as $subscription) {
                $origin = 'https://'.parse_url($subscription->endpoint, PHP_URL_HOST);
                $tokens[$origin] ??= self::jwt($origin);
                $pool->as((string) $subscription->id)->timeout(8)->withHeaders([
                    'Authorization' => 'vapid t='.$tokens[$origin].', k='.self::publicKey(),
                    'TTL' => '86400',
                    'Urgency' => 'high',
                ])->withBody('', 'application/octet-stream')->post($subscription->endpoint);
            }
        });

        $woken = 0;
        foreach ($valid as $subscription) {
            $response = $responses[(string) $subscription->id] ?? null;
            if (! $response instanceof Response) {
                continue; // network hiccup: keep the subscription
            }
            if (in_array($response->status(), [404, 410], true)) {
                $subscription->delete(); // the browser unsubscribed or the app was removed
            } elseif ($response->successful()) {
                $woken++;
            }
        }

        return $woken;
    }

    /** Wakes one browser. Returns false when the subscription is gone (and removes it). */
    public static function wake(PushSubscription $subscription): bool
    {
        $endpoint = $subscription->endpoint;
        $parts = parse_url($endpoint);
        if (! self::allowedEndpoint($endpoint)) {
            $subscription->delete();

            return false;
        }

        try {
            $response = Http::timeout(8)->withHeaders([
                'Authorization' => 'vapid t='.self::jwt('https://'.$parts['host']).', k='.self::publicKey(),
                'TTL' => '86400',
                'Urgency' => 'high',
            ])->withBody('', 'application/octet-stream')->post($endpoint);
        } catch (Throwable) {
            return true; // network hiccup: keep the subscription
        }

        if (in_array($response->status(), [404, 410], true)) {
            $subscription->delete(); // the browser unsubscribed or the app was removed

            return false;
        }

        return true;
    }

    private static function jwt(string $audience): string
    {
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $data = $b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])).'.'.$b64(json_encode([
            'aud' => $audience,
            'exp' => time() + 12 * 3600,
            'sub' => rtrim((string) config('app.url'), '/') ?: 'mailto:admin@localhost',
        ]));

        if (! openssl_sign($data, $der, self::keys()['private'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the push request.');
        }

        return $data.'.'.$b64(self::derToRaw($der));
    }

    /** ECDSA DER signature → 64-byte r||s as JWT wants it. */
    private static function derToRaw(string $der): string
    {
        $offset = 2 + (ord($der[1]) & 0x80 ? (ord($der[1]) & 0x7f) : 0);
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$offset + 1]);
            $int = substr($der, $offset + 2, $len);
            $out .= str_pad(ltrim($int, "\x00"), 32, "\x00", STR_PAD_LEFT);
            $offset += 2 + $len;
        }

        return $out;
    }

    /** Made once per site and kept in settings (private key encrypted with the app key). */
    private static function keys(): array
    {
        if (self::$keys !== null) {
            return self::$keys;
        }
        $keys = &self::$keys;

        $stored = DB::table('settings')->whereIn('key', ['push.public', 'push.private'])->pluck('value', 'key');
        if (isset($stored['push.public'], $stored['push.private'])) {
            try {
                return $keys = ['public' => $stored['push.public'], 'private' => Crypt::decryptString($stored['push.private'])];
            } catch (Throwable) {
                // app key changed: make new keys (admins turn notifications on again)
            }
        }

        $config = self::opensslConfig();
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC] + $config);
        if (! $key || ! openssl_pkey_export($key, $pem, null, $config)) {
            throw new RuntimeException('This server cannot create notification keys (OpenSSL).');
        }
        $details = openssl_pkey_get_details($key);
        $public = rtrim(strtr(base64_encode("\x04".$details['ec']['x'].$details['ec']['y']), '+/', '-_'), '=');

        $now = now();
        DB::table('settings')->updateOrInsert(['key' => 'push.public'], ['value' => $public, 'updated_at' => $now, 'created_at' => $now]);
        DB::table('settings')->updateOrInsert(['key' => 'push.private'], ['value' => Crypt::encryptString($pem), 'updated_at' => $now, 'created_at' => $now]);
        if (isset($stored['push.public'])) {
            PushSubscription::query()->delete(); // keys replaced: old subscriptions used the old key
        }

        return $keys = ['public' => $public, 'private' => $pem];
    }

    /** Windows PHP builds need the path to openssl.cnf to make keys. */
    private static function opensslConfig(): array
    {
        foreach ([getenv('OPENSSL_CONF') ?: null, dirname(PHP_BINARY).'/extras/ssl/openssl.cnf'] as $path) {
            if ($path && is_file($path)) {
                return ['config' => $path];
            }
        }

        return [];
    }
}
