<?php

namespace App\Rendering;

use App\Models\User;
use App\Services\PhotoUploads;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Template inputs ("variables"): what a user fills in.
 *
 * The admin defines them per template, e.g. name (text), phone (phone), address (multiline).
 * Text layers use them anywhere as {{name}} — one input can appear in many places.
 * Photo slots and replaceable images are bound to an input of type "image".
 */
class TemplateFields
{
    public const TYPES = [
        'text' => 'Text (one line)',
        'multiline' => 'Text (several lines)',
        'number' => 'Number',
        'phone' => 'Phone number',
        'email' => 'Email',
        'date' => 'Date',
        'url' => 'Website / link',
        'time' => 'Time',
        'select' => 'Choice (pick from a list)',
        'random_number' => 'Random number (from – to)',
        'random_time' => 'Random time (from – to)',
        'random_name' => 'Random name',
        'random_pick' => 'Random pick from my list',
        'image' => 'Photo / image',
    ];

    /** Types filled with a fresh random value for every user (they can roll again or type their own). */
    public const RANDOM = ['random_number', 'random_name', 'random_pick', 'random_time'];

    /** PHP time formats for time inputs (label shows an example). */
    public const TIME_FORMATS = [
        'h:i A' => '09:45 PM',
        'g:i A' => '9:45 PM',
        'h:i a' => '09:45 pm',
        'H:i' => '21:45',
    ];

    public const MAX_OPTIONS = 50;

    /** PHP date formats the admin can choose for date inputs (label shows an example). */
    public const DATE_FORMATS = [
        'd M Y' => '24 Dec 2026',
        'j F Y' => '24 December 2026',
        'F j, Y' => 'December 24, 2026',
        'd/m/Y' => '24/12/2026',
        'm/d/Y' => '12/24/2026',
        'Y-m-d' => '2026-12-24',
        'l, j F Y' => 'Thursday, 24 December 2026',
    ];

    public const MAX_FIELDS = 30;

    public const TOKEN = '/\{\{\s*([a-z][a-z0-9_]{0,23})\s*\}\}/';

    /** Clean the admin's input definitions. @return list<array> */
    public static function clean(mixed $fields): array
    {
        $clean = [];
        $keys = [];

        foreach (array_slice(array_values(is_array($fields) ? $fields : []), 0, self::MAX_FIELDS) as $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $key = strtolower((string) ($raw['key'] ?? ''));
            if (! preg_match('/^[a-z][a-z0-9_]{0,23}$/', $key) || isset($keys[$key])) {
                continue;
            }
            $keys[$key] = true;

            $type = array_key_exists($raw['type'] ?? '', self::TYPES) ? $raw['type'] : 'text';
            $max = $type === 'multiline' ? 500 : 200;

            $field = [
                'key' => $key,
                'label' => self::text($raw['label'] ?? '', 40) ?: ucfirst(str_replace('_', ' ', $key)),
                'type' => $type,
                'placeholder' => self::text($raw['placeholder'] ?? '', 80),
                'default' => $type === 'image' ? '' : self::text($raw['default'] ?? '', $max, $type === 'multiline'),
                'max' => max(1, min($max, (int) ($raw['max'] ?? 60))),
                'required' => filter_var($raw['required'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'format' => match ($type) {
                    'date' => array_key_exists($raw['format'] ?? '', self::DATE_FORMATS) ? $raw['format'] : 'd M Y',
                    'time', 'random_time' => array_key_exists($raw['format'] ?? '', self::TIME_FORMATS) ? $raw['format'] : 'h:i A',
                    default => 'd M Y',
                },
            ];

            // Numbers: range (random), decimals, thousands commas, text before / after
            if ($type === 'number' || $type === 'random_number') {
                $from = self::num($raw['from'] ?? null, 1000);
                $to = self::num($raw['to'] ?? null, 100000);
                $field += [
                    'from' => min($from, $to),
                    'to' => max($from, $to),
                    'decimals' => max($type === 'number' ? -1 : 0, min(2, (int) ($raw['decimals'] ?? ($type === 'number' ? -1 : 0)))),
                    'grouping' => filter_var($raw['grouping'] ?? ($type === 'random_number'), FILTER_VALIDATE_BOOLEAN),
                    'prefix' => self::text($raw['prefix'] ?? '', 12),
                    'suffix' => self::text($raw['suffix'] ?? '', 16),
                ];
            }
            if ($type === 'select' || $type === 'random_pick') {
                $field['options'] = self::options($raw['options'] ?? []);
            }
            if ($type === 'random_time') {
                // Range like 09:10 – 09:50 (24-hour). A reversed range is swapped.
                $from = self::time((string) ($raw['time_from'] ?? '')) ? (string) $raw['time_from'] : '09:00';
                $to = self::time((string) ($raw['time_to'] ?? '')) ? (string) $raw['time_to'] : '18:00';
                $field['time_from'] = min($from, $to);
                $field['time_to'] = max($from, $to);
                if ($field['default'] !== '' && ! self::time($field['default'])) {
                    $field['default'] = '';
                }
            }
            if ($type === 'random_name') {
                $field['names'] = array_key_exists($raw['names'] ?? '', RandomNames::LISTS) ? $raw['names'] : 'pk_any';
                $field['style'] = array_key_exists($raw['style'] ?? '', RandomNames::STYLES) ? $raw['style'] : 'full';
            }

            $clean[] = $field;
        }

        return $clean;
    }

    /** Values used for admin previews and thumbnails: every input shows its default. */
    public static function samples(array $fields): array
    {
        $values = [];

        foreach ($fields as $field) {
            if ($field['type'] !== 'image') {
                $values[$field['key']] = self::display($field, $field['default'] !== '' ? $field['default'] : self::sample($field));
            }
        }

        return $values;
    }

    /**
     * Check what a user sent and turn it into render values.
     *
     * @param  bool  $strict  final render: required inputs must be filled
     * @return array{0: array<string, string>, 1: array<string, string>, 2: array<string, string>}
     *                         [values for rendering, photo paths, raw values to store]
     */
    public static function resolve(array $fields, array $input, array $photoTokens, User $user, bool $strict): array
    {
        $values = [];
        $photos = [];
        $raw = [];
        $errors = [];

        foreach ($fields as $field) {
            $key = $field['key'];

            if ($field['type'] === 'image') {
                $path = PhotoUploads::path($user, $photoTokens[$key] ?? null);
                if ($path) {
                    $photos[$key] = $path;
                } elseif ($strict && $field['required']) {
                    $errors["photos.{$key}"] = "Please add a photo for {$field['label']}.";
                }

                continue;
            }

            $value = $input[$key] ?? null;
            $value = is_scalar($value) ? self::text((string) $value, 2000, $field['type'] === 'multiline') : $field['default'];
            $value = trim($value);

            if (mb_strlen($value) > $field['max']) {
                $errors["values.{$key}"] = "{$field['label']}: maximum {$field['max']} characters.";
            } elseif ($value === '' && $strict && $field['required']) {
                $errors["values.{$key}"] = "{$field['label']} is required.";
            } elseif ($value !== '' && ($message = self::invalid($field, $value))) {
                $errors["values.{$key}"] = $message;
            }

            $raw[$key] = mb_substr($value, 0, $field['max']);
            $values[$key] = self::display($field, $raw[$key]);
        }

        // While typing, show the preview anyway; the final render must be valid.
        if ($errors && $strict) {
            throw ValidationException::withMessages($errors);
        }

        return [$values, $photos, $raw];
    }

    /** What a user's form starts with: random types get a fresh random value, others the admin's default. */
    public static function initial(array $field): string
    {
        return in_array($field['type'], self::RANDOM, true) ? self::random($field) : (string) $field['default'];
    }

    /** A new random value for a random input (raw, before formatting). */
    public static function random(array $field): string
    {
        switch ($field['type']) {
            case 'random_number':
                $scale = 10 ** max(0, $field['decimals'] ?? 0);
                $n = random_int((int) ceil($field['from'] * $scale), max((int) ceil($field['from'] * $scale), (int) floor($field['to'] * $scale))) / $scale;

                return number_format($n, max(0, $field['decimals'] ?? 0), '.', '');
            case 'random_time':
                $minute = random_int(self::minutes($field['time_from']), max(self::minutes($field['time_from']), self::minutes($field['time_to'])));

                return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
            case 'random_name':
                return RandomNames::pick($field['names'] ?? 'pk_any', $field['style'] ?? 'full');
            case 'random_pick':
                $options = $field['options'] ?? [];

                return $options ? $options[random_int(0, count($options) - 1)] : '';
        }

        return (string) $field['default'];
    }

    /** Stable example value for admin previews when no sample was typed. */
    private static function sample(array $field): string
    {
        return match ($field['type']) {
            'random_number' => number_format($field['from'] + ($field['to'] - $field['from']) * 0.37, max(0, $field['decimals']), '.', ''),
            'random_name' => RandomNames::sample($field['names'], $field['style']),
            'random_pick', 'select' => $field['options'][0] ?? '',
            'time' => '21:45',
            'random_time' => (function () use ($field) {
                $mid = intdiv(self::minutes($field['time_from']) + self::minutes($field['time_to']), 2);

                return sprintf('%02d:%02d', intdiv($mid, 60), $mid % 60);
            })(),
            default => '',
        };
    }

    /** Put input values into a text: "Call {{phone}}" → "Call 0300 1234567" */
    public static function fill(string $text, array $values): string
    {
        return preg_replace_callback(self::TOKEN, fn ($m) => $values[$m[1]] ?? '', $text) ?? $text;
    }

    /** @return list<string> input keys used in a text */
    public static function tokens(string $text): array
    {
        preg_match_all(self::TOKEN, $text, $m);

        return array_values(array_unique($m[1]));
    }

    private static function invalid(array $field, string $value): ?string
    {
        $label = $field['label'];

        return match ($field['type']) {
            'number' => preg_match('/^-?[0-9][0-9,]*(\.[0-9]+)?$/', $value) ? null : "{$label} must be a number.",
            'phone' => preg_match('/^\+?[0-9 ()\-]{3,24}$/', $value) ? null : "{$label} must be a phone number (digits, spaces, + and -).",
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) ? null : "{$label} must be an email address.",
            'url' => preg_match('~^(https?://)?[a-z0-9.-]+\.[a-z]{2,}(/\S*)?$~i', $value) ? null : "{$label} must be a website address.",
            'date' => self::date($value) ? null : "{$label} must be a date.",
            'time' => self::time($value) ? null : "{$label} must be a time.",
            'random_time' => ! self::time($value)
                ? "{$label} must be a time."
                : ($value < $field['time_from'] || $value > $field['time_to']
                    ? "{$label} must be between ".self::showTime($field['time_from'], $field['format']).' and '.self::showTime($field['time_to'], $field['format']).'.'
                    : null),
            'select', 'random_pick' => ! ($field['options'] ?? []) || in_array($value, $field['options'], true) ? null : "{$label}: choose one of the options.",
            'random_number' => self::number($value) === null
                ? "{$label} must be a number."
                : (self::number($value) < $field['from'] || self::number($value) > $field['to']
                    ? "{$label} must be between ".self::plain($field['from']).' and '.self::plain($field['to']).'.'
                    : null),
            default => null,
        };
    }

    /** How a value appears in the image (dates use the admin's chosen format). */
    private static function display(array $field, string $value): string
    {
        if ($field['type'] === 'date' && $value !== '' && ($date = self::date($value))) {
            return $date->format($field['format']);
        }
        if (($field['type'] === 'time' || $field['type'] === 'random_time') && $value !== '' && ($time = self::time($value))) {
            return $time->format($field['format']);
        }
        if (($field['type'] === 'number' || $field['type'] === 'random_number') && $value !== '' && self::number($value) !== null) {
            return ($field['prefix'] ?? '').self::formatNumber($value, $field).($field['suffix'] ?? '');
        }

        return $value;
    }

    /** 12500.5 → "12,500.50" with the input's decimals and thousands commas (-1 decimals: as typed). */
    private static function formatNumber(string $value, array $field): string
    {
        $plain = str_replace(',', '', $value);
        $decimals = $field['decimals'] ?? -1;
        $sep = ($field['grouping'] ?? false) ? ',' : '';

        if ($decimals >= 0) {
            return number_format((float) $plain, $decimals, '.', $sep);
        }
        if ($sep === '') {
            return $value;
        }
        [$int, $frac] = array_pad(explode('.', $plain, 2), 2, null);
        $neg = str_starts_with($int, '-');
        $int = ltrim($int, '-');

        return ($neg ? '-' : '').preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $int).($frac !== null ? '.'.$frac : '');
    }

    private static function number(string $value): ?float
    {
        $plain = str_replace(',', '', trim($value));

        return preg_match('/^-?\d+(\.\d+)?$/', $plain) ? (float) $plain : null;
    }

    private static function plain(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ','), '0'), '.');
    }

    private static function num(mixed $value, float $fallback): float
    {
        return is_numeric($value) ? max(-1e12, min(1e12, round((float) $value, 2))) : $fallback;
    }

    /** @return list<string> up to 50 tidy, different options (from a list or one per line) */
    private static function options(mixed $value): array
    {
        $items = is_array($value) ? $value : preg_split('/\R/u', is_scalar($value) ? (string) $value : '');
        $out = [];
        foreach ($items as $item) {
            $item = trim(self::text($item, 80));
            if ($item !== '' && ! in_array($item, $out, true)) {
                $out[] = $item;
            }
        }

        return array_slice($out, 0, self::MAX_OPTIONS);
    }

    /** "21:45" in the input's format, e.g. "09:45 PM" (for hints and messages). */
    public static function showTime(string $value, string $format): string
    {
        return ($time = self::time($value)) ? $time->format($format) : $value;
    }

    /** "09:10" → 550 */
    private static function minutes(string $value): int
    {
        return self::time($value) ? (int) substr($value, 0, 2) * 60 + (int) substr($value, 3, 2) : 0;
    }

    private static function time(string $value): ?Carbon
    {
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) {
            return null;
        }

        return Carbon::createFromFormat('!H:i', $value);
    }

    private static function date(string $value): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);

            return $date && $date->format('Y-m-d') === $value ? $date : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function text(mixed $value, int $max, bool $multiline = false): string
    {
        $value = is_scalar($value) ? (string) $value : '';
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace($multiline ? '/[\x00-\x09\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', $multiline ? '' : ' ', $value) ?? '';

        return mb_substr($value, 0, $max);
    }
}
