<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Gateway and manual-payment options. Kept apart from the site texts so they never reach
 * the views by accident; the gateway secret key is stored encrypted with the app key.
 */
class PaymentSettings
{
    /** HaoxPay PKR payment method codes. */
    public const METHODS = [
        'PKR_Easypaisa' => 'Easypaisa',
        'PKR_Jazzcash' => 'JazzCash',
        'PKR_EasypaisaQR' => 'Easypaisa QR',
        'PKR_JazzcashQR' => 'JazzCash QR',
        'PKR_Bank' => 'Bank account',
    ];

    private static ?array $loaded = null;

    public static function all(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        try {
            return self::$loaded = Cache::rememberForever('ds_pay_settings', fn () => DB::table('settings')
                ->where('key', 'like', 'pay.%')->pluck('value', 'key')->all());
        } catch (Throwable) {
            return [];
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        return (string) (self::all()['pay.'.$key] ?? $default);
    }

    public static function on(string $key): bool
    {
        return self::get($key) === '1';
    }

    public static function save(array $values): void
    {
        $now = now();
        foreach ($values as $key => $value) {
            DB::table('settings')->updateOrInsert(['key' => 'pay.'.$key], ['value' => (string) $value, 'updated_at' => $now, 'created_at' => $now]);
        }
        Cache::forget('ds_pay_settings');
        self::$loaded = null;
    }

    public static function secret(): string
    {
        $stored = self::get('gateway_secret');
        if ($stored === '') {
            return '';
        }

        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            return ''; // app key changed: the admin must enter the key again
        }
    }

    public static function saveSecret(?string $secret): void
    {
        self::save(['gateway_secret' => $secret ? Crypt::encryptString($secret) : '']);
    }

    public static function hasSecret(): bool
    {
        return self::secret() !== '';
    }

    public static function gatewayReady(): bool
    {
        return self::on('gateway_on') && self::get('merchant_id') !== '' && self::hasSecret() && self::methods() !== [];
    }

    /** @return array<string, string> enabled method code => label */
    public static function methods(): array
    {
        $codes = array_filter(array_map('trim', explode(',', self::get('gateway_methods'))));

        return array_intersect_key(self::METHODS, array_flip($codes));
    }

    public static function manualReady(): bool
    {
        return self::on('manual_on') && self::accounts() !== [];
    }

    /**
     * Accounts users can send money to, one per line: "Easypaisa | Account title | 03001234567".
     *
     * @return list<array{method: string, title: string, number: string}>
     */
    public static function accounts(): array
    {
        $accounts = [];
        foreach (explode("\n", self::get('manual_accounts')) as $line) {
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) >= 3 && $parts[0] !== '' && $parts[2] !== '') {
                $accounts[] = ['method' => mb_substr($parts[0], 0, 40), 'title' => mb_substr($parts[1], 0, 80), 'number' => mb_substr($parts[2], 0, 40)];
            }
        }

        return $accounts;
    }

    /** @return list<string> */
    public static function callbackIps(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', self::get('callback_ips')))));
    }
}
