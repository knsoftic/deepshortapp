<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Which AI reads the words when a design image is turned into a template.
 * The admin picks a provider and model in Admin → AI settings; each provider keeps its own
 * API key, stored encrypted and never shown again. Keys go only to that provider's address.
 */
class AiSettings
{
    /** kind: how we talk to it. base: API address (OpenAI-style providers). */
    public const PROVIDERS = [
        'anthropic' => ['label' => 'Claude (Anthropic)', 'kind' => 'anthropic', 'base' => 'https://api.anthropic.com', 'model' => 'claude-opus-5-6',
            'note' => 'Best at reading designs. Paid.', 'keys' => 'https://platform.claude.com/settings/keys'],
        'openai' => ['label' => 'OpenAI (ChatGPT)', 'kind' => 'openai', 'base' => 'https://api.openai.com/v1', 'model' => 'gpt-5-mini',
            'note' => 'Paid.', 'keys' => 'https://platform.openai.com/api-keys'],
        'gemini' => ['label' => 'Google Gemini', 'kind' => 'gemini', 'base' => 'https://generativelanguage.googleapis.com/v1beta', 'model' => 'gemini-2.5-flash',
            'note' => 'Has a free tier with daily limits.', 'keys' => 'https://aistudio.google.com/apikey'],
        'openrouter' => ['label' => 'OpenRouter (many models)', 'kind' => 'openai', 'base' => 'https://openrouter.ai/api/v1', 'model' => 'google/gemini-2.5-flash',
            'note' => 'One key for many AIs. Models ending in ":free" cost nothing, with limits.', 'keys' => 'https://openrouter.ai/settings/keys'],
        'groq' => ['label' => 'Groq', 'kind' => 'openai', 'base' => 'https://api.groq.com/openai/v1', 'model' => 'meta-llama/llama-4-scout-17b-16e-instruct',
            'note' => 'Very fast, has a free tier.', 'keys' => 'https://console.groq.com/keys'],
        'mistral' => ['label' => 'Mistral', 'kind' => 'openai', 'base' => 'https://api.mistral.ai/v1', 'model' => 'mistral-medium-latest',
            'note' => 'Has a free tier.', 'keys' => 'https://console.mistral.ai/api-keys'],
        'xai' => ['label' => 'xAI (Grok)', 'kind' => 'openai', 'base' => 'https://api.x.ai/v1', 'model' => 'grok-4',
            'note' => 'Paid.', 'keys' => 'https://console.x.ai'],
        'custom' => ['label' => 'Other (OpenAI-compatible)', 'kind' => 'openai', 'base' => '', 'model' => '',
            'note' => 'Any service that works like the OpenAI API (Together, DeepInfra, your own server…).', 'keys' => ''],
    ];

    public static function provider(): string
    {
        $p = Settings::raw('ai.provider');

        return isset(self::PROVIDERS[$p]) ? $p : 'anthropic';
    }

    public static function info(?string $provider = null): array
    {
        return self::PROVIDERS[$provider ?? self::provider()];
    }

    public static function model(?string $provider = null): string
    {
        $provider ??= self::provider();
        $model = trim(Settings::raw('ai.model.'.$provider));
        if ($model === '' && $provider === 'anthropic') {
            $model = (string) config('services.anthropic.model');
        }

        return $model !== '' ? $model : self::PROVIDERS[$provider]['model'];
    }

    public static function baseUrl(?string $provider = null): string
    {
        $provider ??= self::provider();

        return $provider === 'custom' ? rtrim(Settings::raw('ai.base_url'), '/') : self::PROVIDERS[$provider]['base'];
    }

    public static function key(?string $provider = null): string
    {
        $provider ??= self::provider();
        $stored = Settings::raw('ai.key.'.$provider);
        if ($stored !== '') {
            try {
                return Crypt::decryptString($stored);
            } catch (Throwable) {
                return ''; // app key changed: enter the key again
            }
        }

        return $provider === 'anthropic' ? (string) config('services.anthropic.key') : '';
    }

    public static function hasKey(string $provider): bool
    {
        return self::key($provider) !== '';
    }

    public static function saveKey(string $provider, ?string $key): void
    {
        Settings::save(['ai.key.'.$provider => $key ? Crypt::encryptString($key) : '']);
    }

    /** Ready to read words: a key (or, for Claude on a developer machine, an `ant` sign-in), a model and an address. */
    public static function ready(): bool
    {
        $p = self::provider();
        $signedIn = $p === 'anthropic' && config('services.anthropic.profile');

        return (self::hasKey($p) || $signedIn) && self::model($p) !== '' && self::safeUrl(self::baseUrl($p));
    }

    public static function validModel(string $model): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9._:\/@+-]{1,120}$/', $model);
    }

    /** Only https addresses on the public internet (never this server or a private network). */
    public static function safeUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = trim($parts['host'], '[]');
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if ($ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }
}
