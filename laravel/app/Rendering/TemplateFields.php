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
        'random_phone' => 'Random mobile number (Pakistan)',
        'random_name' => 'Random name',
        'random_pick' => 'Random pick from my list',
        'image' => 'Photo / image',
    ];

    /** Types filled with a fresh random value for every user (they can roll again or type their own). */
    public const RANDOM = ['random_number', 'random_name', 'random_pick', 'random_time', 'random_phone'];

    /** Pakistani mobile networks: [name, codes, short label]. The admin can add more codes per input. */
    public const NETWORKS = [
        'jazz' => ['Jazz', ['0300', '0301', '0302', '0303', '0304', '0305', '0306', '0307', '0308', '0309', '0320', '0321', '0322', '0323', '0324', '0325'], '0300–0309, 0320–0325'],
        'zong' => ['Zong', ['0310', '0311', '0312', '0313', '0314', '0315', '0316', '0317', '0318', '0319'], '0310–0319'],
        'ufone' => ['Ufone', ['0330', '0331', '0332', '0333', '0334', '0335', '0336', '0337'], '0330–0337'],
        'telenor' => ['Telenor', ['0340', '0341', '0342', '0343', '0344', '0345', '0346', '0347', '0348', '0349'], '0340–0349'],
    ];

    /** How a mobile number is shown (example for 03012345678). */
    public const PHONE_FORMATS = [
        'plain' => '03012345678',
        'dash' => '0301-2345678',
        'space' => '0301 2345678',
        'space3' => '0301 234 5678',
        'intl' => '+92 301 2345678',
        'intl_plain' => '+923012345678',
        'intl_dash' => '+92-301-2345678',
        'intl_zero' => '+92 0301 2345678',
    ];

    /** Characters that may stand in for hidden digits. */
    public const MASK_CHARS = ['*', 'x', 'X', '•', '#', '-'];

    /** PHP time formats for time inputs (labels are made by formats()). */
    public const TIME_FORMATS = [
        'h:i A' => '', 'g:i A' => '', 'h:i a' => '', 'g:i a' => '', 'h:iA' => '', 'g:iA' => '',
        'h:i' => '12-hour, no AM/PM', 'g:i' => '12-hour, no AM/PM', 'h.i A' => '', 'H:i' => '24-hour', 'H.i' => '24-hour',
        'custom' => 'Custom…',
    ];

    public const MAX_OPTIONS = 50;

    /** PHP date formats the admin can choose for date inputs (labels are made by formats()). */
    public const DATE_FORMATS = [
        'd M Y' => '', 'j M Y' => '', 'd M, Y' => '', 'j M, Y' => '', 'd-M-Y' => '', 'd F Y' => '', 'j F Y' => '',
        'jS F Y' => '', 'jS M Y' => '', 'M d, Y' => '', 'M j, Y' => '', 'F d, Y' => '', 'F j, Y' => '', 'F jS, Y' => '',
        'd/m/Y' => '', 'j/n/Y' => '', 'd/m/y' => '', 'd-m-Y' => '', 'd.m.Y' => '', 'm/d/Y' => '', 'n/j/Y' => '', 'm-d-Y' => '',
        'Y-m-d' => '', 'Y/m/d' => '', 'D, d M Y' => '', 'D, M j, Y' => '', 'l, j F Y' => '', 'l, F j, Y' => '',
        'd M' => '', 'M d' => '', 'M Y' => '', 'F Y' => '',
        'custom' => 'Custom…',
    ];

    /** Letter case of a formatted date or time ("24 DEC 2026"). */
    public const CASES = ['' => 'As written', 'upper' => 'ALL CAPITALS', 'lower' => 'all small', 'title' => 'First Letter Of Each Word', 'sentence' => 'First letter only'];

    /** Inputs whose letters can be made capital or small. */
    public const CASE_TYPES = ['text', 'multiline', 'select', 'random_name', 'random_pick', 'date', 'time', 'random_time'];

    /** Friendly pattern letters for custom formats → PHP date() letters (longest first). */
    private const DATE_TOKENS = ['DDDD' => 'l', 'DDD' => 'D', 'Do' => 'jS', 'DD' => 'd', 'D' => 'j', 'MMMM' => 'F', 'MMM' => 'M', 'MM' => 'm', 'M' => 'n', 'YYYY' => 'Y', 'YY' => 'y'];

    private const TIME_TOKENS = ['HH' => 'H', 'H' => 'G', 'hh' => 'h', 'h' => 'g', 'mm' => 'i', 'ss' => 's', 'A' => 'A', 'a' => 'a'];

    /**
     * The format choices with an example of each (date: Friday 4 December 2026, time: 9:05 PM),
     * so the difference between "04" and "4" shows.
     *
     * @return array<string, string>
     */
    public static function formats(string $kind): array
    {
        $sample = $kind === 'date' ? Carbon::create(2026, 12, 4) : Carbon::create(2026, 12, 4, 21, 5);
        $out = [];
        foreach ($kind === 'date' ? self::DATE_FORMATS : self::TIME_FORMATS as $format => $note) {
            $out[$format] = $format === 'custom' ? $note : $sample->format($format).($note !== '' ? " ({$note})" : '');
        }

        return $out;
    }

    /** The PHP format of a date or time input (its choice, or its own pattern). */
    public static function phpFormat(array $field): string
    {
        $time = $field['type'] !== 'date';
        $format = (string) ($field['format'] ?? '');
        if ($format !== 'custom') {
            return $format !== '' ? $format : ($time ? 'h:i A' : 'd M Y');
        }

        return self::fromPattern((string) ($field['pattern'] ?? ''), $time) ?: ($time ? 'h:i A' : 'd M Y');
    }

    /**
     * "DD MMM, YYYY" → "d M, Y"; "hh:mm" → "h:i". Words in [brackets] stay as written,
     * every other sign is kept as it is.
     */
    public static function fromPattern(string $pattern, bool $time): string
    {
        $tokens = $time ? self::TIME_TOKENS : self::DATE_TOKENS;
        $out = '';
        $i = 0;
        $len = mb_strlen($pattern);
        while ($i < $len) {
            $c = mb_substr($pattern, $i, 1);
            if ($c === '[' && ($end = mb_strpos($pattern, ']', $i)) !== false) {
                foreach (mb_str_split(mb_substr($pattern, $i + 1, $end - $i - 1)) as $literal) {
                    $out .= '\\'.$literal;
                }
                $i = $end + 1;

                continue;
            }
            foreach ($tokens as $token => $php) {
                if (mb_substr($pattern, $i, mb_strlen($token)) === $token) {
                    $out .= $php;
                    $i += mb_strlen($token);

                    continue 2;
                }
            }
            $out .= '\\'.$c;
            $i++;
        }

        return $out;
    }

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

            // Dates and times: own pattern ("DD MMM, YYYY", "hh:mm") and letter case ("DEC")
            if (in_array($type, ['date', 'time', 'random_time'], true)) {
                $pattern = trim(self::text($raw['pattern'] ?? '', 40));
                if ($pattern !== '') {
                    $field['pattern'] = $pattern;
                }
                if ($field['format'] === 'custom' && $pattern === '') {
                    $field['format'] = $type === 'date' ? 'd M Y' : 'h:i A';
                }
            }
            $case = $raw['case'] ?? '';
            if (in_array($type, self::CASE_TYPES, true) && is_string($case) && $case !== '' && array_key_exists($case, self::CASES)) {
                $field['case'] = $case;
            }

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
                if ($type === 'random_number') {
                    // Steps: 100 gives 1,000 · 1,100 · 1,200 … (the smallest step follows the decimals)
                    $field['step'] = self::step($raw['step'] ?? null, $field['decimals']);
                }
            }
            if ($type === 'select' || $type === 'random_pick') {
                $field['options'] = self::options($raw['options'] ?? []);
            }
            if ($type === 'random_phone') {
                $networks = $raw['networks'] ?? null;
                $field['networks'] = is_array($networks)
                    ? array_values(array_intersect(array_keys(self::NETWORKS), array_filter($networks, 'is_string')))
                    : array_keys(self::NETWORKS);
                $codes = $raw['codes'] ?? '';
                $codes = is_array($codes) ? implode(',', array_filter($codes, 'is_scalar')) : (is_scalar($codes) ? (string) $codes : '');
                preg_match_all('/03\d\d/', $codes, $m);
                $field['codes'] = array_slice(array_values(array_unique($m[0])), 0, 30);
                $field['phone_format'] = array_key_exists($raw['phone_format'] ?? '', self::PHONE_FORMATS) ? $raw['phone_format'] : 'dash';
                // Hidden digits: how many, how many stay visible at the end, and the sign shown instead
                $field['mask'] = filter_var($raw['mask'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $field['mask_char'] = in_array($raw['mask_char'] ?? '', self::MASK_CHARS, true) ? $raw['mask_char'] : '*';
                $field['mask_count'] = max(1, min(9, (int) ($raw['mask_count'] ?? 3)));
                $field['mask_keep'] = max(0, min(9 - $field['mask_count'], (int) ($raw['mask_keep'] ?? 4)));
            }
            if ($type === 'random_time') {
                // Starting range like 09:10 – 09:50 (24-hour); each user can change it.
                // "From" later than "to" (23:50 – 00:10) runs past midnight.
                $field['time_from'] = self::time((string) ($raw['time_from'] ?? '')) ? (string) $raw['time_from'] : '09:00';
                $field['time_to'] = self::time((string) ($raw['time_to'] ?? '')) ? (string) $raw['time_to'] : '18:00';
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
                $decimals = max(0, $field['decimals'] ?? 0);
                $step = self::step($field['step'] ?? null, $decimals);
                $count = (int) floor(($field['to'] - $field['from']) / $step + 1e-9);
                $n = min($field['to'], $field['from'] + random_int(0, max(0, min($count, 1_000_000_000))) * $step);

                return number_format($n, $decimals, '.', '');
            case 'random_phone':
                $codes = self::phoneCodes($field);

                return $codes[random_int(0, count($codes) - 1)].random_int(1, 9).str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            case 'random_time':
                [$from, $to] = self::span($field);
                $minute = random_int($from, $to) % 1440;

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
            'random_phone' => (self::phoneCodes($field)[0] ?? '0300').'1234567',
            'random_time' => (function () use ($field) {
                [$from, $to] = self::span($field);
                $mid = intdiv($from + $to, 2) % 1440;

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
            'time', 'random_time' => self::time($value) ? null : "{$label} must be a time.",
            'random_phone' => self::mobile($value) ? null : "{$label} must be a mobile number like 0301-2345678.",
            'select', 'random_pick' => ! ($field['options'] ?? []) || in_array($value, $field['options'], true) ? null : "{$label}: choose one of the options.",
            'random_number' => self::number($value) === null ? "{$label} must be a number." : null,
            default => null,
        };
    }

    /** How a value appears in the image (dates use the admin's chosen format). */
    private static function display(array $field, string $value): string
    {
        if ($field['type'] === 'date' && $value !== '' && ($date = self::date($value))) {
            return self::lettersCase($date->format(self::phpFormat($field)), $field);
        }
        if ($field['type'] === 'random_phone' && $value !== '' && ($mobile = self::mobile($value))) {
            return self::showMobile($mobile, $field);
        }
        if (($field['type'] === 'time' || $field['type'] === 'random_time') && $value !== '' && ($time = self::time($value))) {
            return self::lettersCase($time->format(self::phpFormat($field)), $field);
        }
        if (($field['type'] === 'number' || $field['type'] === 'random_number') && $value !== '' && self::number($value) !== null) {
            return ($field['prefix'] ?? '').self::formatNumber($value, $field).($field['suffix'] ?? '');
        }

        return in_array($field['type'], self::CASE_TYPES, true) ? self::lettersCase($value, $field) : $value;
    }

    private static function lettersCase(string $text, array $field): string
    {
        return match ($field['case'] ?? '') {
            'upper' => mb_strtoupper($text),
            'lower' => mb_strtolower($text),
            'title' => mb_convert_case(mb_strtolower($text), MB_CASE_TITLE),
            'sentence' => mb_strtoupper(mb_substr(ltrim($text), 0, 1)).mb_strtolower(mb_substr(ltrim($text), 1)),
            default => $text,
        };
    }

    /**
     * "03012345678" in the input's layout, with digits hidden when asked:
     * hide 3 keep 4 → 0301-***5678, hide 4 keep 3 with x → 0301xxxx678.
     */
    public static function showMobile(string $mobile, array $field): string
    {
        $digits = str_split(substr($mobile, 1)); // 3012345678: the code without its 0, then 7 digits
        if ($field['mask'] ?? false) {
            $count = max(1, min(9, (int) ($field['mask_count'] ?? 3)));
            $keep = max(0, min(9 - $count, (int) ($field['mask_keep'] ?? 4)));
            $char = in_array($field['mask_char'] ?? '*', self::MASK_CHARS, true) ? $field['mask_char'] : '*';
            for ($i = 10 - $keep - $count; $i < 10 - $keep; $i++) {
                $digits[$i] = $char;
            }
        }
        $code = implode('', array_slice($digits, 0, 3));
        $rest = implode('', array_slice($digits, 3));

        return match ($field['phone_format'] ?? 'dash') {
            'plain' => "0{$code}{$rest}",
            'space' => "0{$code} {$rest}",
            'space3' => "0{$code} ".mb_substr($rest, 0, 3).' '.mb_substr($rest, 3),
            'intl' => "+92 {$code} {$rest}",
            'intl_plain' => "+92{$code}{$rest}",
            'intl_dash' => "+92-{$code}-{$rest}",
            'intl_zero' => "+92 0{$code} {$rest}",
            default => "0{$code}-{$rest}",
        };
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

    /** The format a date or time input's value is shown in, for the editor's preview of a pattern. */
    public static function showSample(array $field): string
    {
        return self::display($field, $field['type'] === 'date' ? '2026-12-04' : '21:05');
    }

    /**
     * A random time input with the range the user chose (["from" => "14:00", "to" => "14:30"]).
     * Anything that is not a valid time keeps the admin's starting range.
     */
    public static function withRange(array $field, mixed $range): array
    {
        if ($field['type'] === 'random_number' && is_array($range)) {
            // The user's own minimum, maximum and step
            $read = fn (string $k) => is_scalar($range[$k] ?? null) ? self::number((string) $range[$k]) : null;
            $from = $read('from');
            $to = $read('to');
            if ($from !== null) {
                $field['from'] = max(-1e12, min(1e12, $from));
            }
            if ($to !== null) {
                $field['to'] = max(-1e12, min(1e12, $to));
            }
            if ($field['from'] > $field['to']) {
                [$field['from'], $field['to']] = [$field['to'], $field['from']];
            }
            if (($step = $read('step')) !== null) {
                $field['step'] = self::step($step, max(0, $field['decimals'] ?? 0));
            }

            return $field;
        }
        if ($field['type'] === 'random_phone' && is_array($range)) {
            // One network the user picked (from the admin's list)
            $network = $range['network'] ?? '';
            if (is_string($network) && in_array($network, $field['networks'] ?? [], true)) {
                $field['networks'] = [$network];
                $field['codes'] = [];
            }

            return $field;
        }
        if ($field['type'] !== 'random_time' || ! is_array($range)) {
            return $field;
        }
        foreach (['from' => 'time_from', 'to' => 'time_to'] as $in => $key) {
            $value = is_string($range[$in] ?? null) ? $range[$in] : '';
            if (self::time($value)) {
                $field[$key] = $value;
            }
        }

        return $field;
    }

    /** @return array{0: int, 1: int} the range in minutes; "to" passes 1440 when it runs past midnight */
    private static function span(array $field): array
    {
        $from = self::minutes($field['time_from']);
        $to = self::minutes($field['time_to']);

        return [$from, $to < $from ? $to + 1440 : $to];
    }

    /** @return list<string> codes a random mobile number can start with (all networks when none are set) */
    public static function phoneCodes(array $field): array
    {
        $codes = [];
        foreach ($field['networks'] ?? [] as $network) {
            $codes = array_merge($codes, self::NETWORKS[$network][1] ?? []);
        }
        $codes = array_values(array_unique(array_merge($codes, $field['codes'] ?? [])));

        return $codes ?: array_merge(...array_map(fn ($n) => $n[1], array_values(self::NETWORKS)));
    }

    /** @return array<string, array{0: string, 1: list<string>, 2: string}> the networks this input uses */
    public static function phoneNetworks(array $field): array
    {
        return array_intersect_key(self::NETWORKS, array_flip($field['networks'] ?? []));
    }

    /** "0301-2345678", "+92 301 2345678" … → "03012345678", or null when it is not a mobile number */
    private static function mobile(string $value): ?string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';
        if (strlen($digits) === 12 && str_starts_with($digits, '92')) {
            $digits = '0'.substr($digits, 2);
        } elseif (strlen($digits) === 10 && str_starts_with($digits, '3')) {
            $digits = '0'.$digits;
        }

        return preg_match('/^03\d{9}$/', $digits) && preg_match('/^[0-9 +()\-]{10,20}$/', trim($value)) ? $digits : null;
    }

    /** 1234.5 → "1234.5" (plain, for range boxes) */
    public static function plainNumber(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    /** A step above zero, at least the smallest the decimals allow (1, 0.1 or 0.01). */
    private static function step(mixed $value, int $decimals): float
    {
        $min = 1 / (10 ** max(0, $decimals));
        $step = is_numeric($value) ? round((float) $value, 2) : $min;

        return max($min, min(1e12, $step));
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
