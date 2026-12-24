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
        'image' => 'Photo / image',
    ];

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

            $clean[] = [
                'key' => $key,
                'label' => self::text($raw['label'] ?? '', 40) ?: ucfirst(str_replace('_', ' ', $key)),
                'type' => $type,
                'placeholder' => self::text($raw['placeholder'] ?? '', 80),
                'default' => $type === 'image' ? '' : self::text($raw['default'] ?? '', $max, $type === 'multiline'),
                'max' => max(1, min($max, (int) ($raw['max'] ?? 60))),
                'required' => filter_var($raw['required'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'format' => $type === 'date' && array_key_exists($raw['format'] ?? '', self::DATE_FORMATS) ? $raw['format'] : 'd M Y',
            ];
        }

        return $clean;
    }

    /** Values used for admin previews and thumbnails: every input shows its default. */
    public static function samples(array $fields): array
    {
        $values = [];

        foreach ($fields as $field) {
            if ($field['type'] !== 'image') {
                $values[$field['key']] = self::display($field, $field['default']);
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
            default => null,
        };
    }

    /** How a value appears in the image (dates use the admin's chosen format). */
    private static function display(array $field, string $value): string
    {
        if ($field['type'] === 'date' && $value !== '' && ($date = self::date($value))) {
            return $date->format($field['format']);
        }

        return $value;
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
