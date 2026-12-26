<?php

namespace App\Rendering;

use Illuminate\Support\Str;

/**
 * Cleans a design coming from the editor: only known layer types and properties are kept,
 * numbers are clamped and colours checked. Everything saved or rendered goes through here.
 */
class DesignSanitizer
{
    private const COMMON = [
        'x' => ['int', -10000, 10000, 0],
        'y' => ['int', -10000, 10000, 0],
        'w' => ['int', 1, TemplateRenderer::MAX_SIDE, 200],
        'h' => ['int', 1, TemplateRenderer::MAX_SIDE, 100],
        'rotation' => ['float', -360, 360, 0],
        'opacity' => ['int', 0, 100, 100],
        'visible' => ['bool', true],
        'locked' => ['bool', false],
        'group' => ['group', ''],
    ];

    private const PICTURE = [
        'fit' => ['enum', ['cover', 'contain', 'stretch'], 'cover'],
        'focusX' => ['int', 0, 100, 50],
        'focusY' => ['int', 0, 100, 50],
        'radius' => ['int', 0, 2000, 0],
        'mask' => ['enum', ['none', 'circle'], 'none'],
        'flipX' => ['bool', false],
        'flipY' => ['bool', false],
        'grayscale' => ['bool', false],
        'brightness' => ['int', -100, 100, 0],
        'contrast' => ['int', -100, 100, 0],
        'blur' => ['int', 0, 20, 0],
        'tint' => ['color', ''],
    ];

    private const TYPES = [
        'text' => [
            'text' => ['string', 2000, 'Text'],
            'font' => ['font', 'sans'],
            'size' => ['float', 4, 1000, 48],
            'color' => ['color', '#111111'],
            'align' => ['enum', ['left', 'center', 'right'], 'left'],
            'valign' => ['enum', ['top', 'middle', 'bottom'], 'top'],
            'lineHeight' => ['float', 0.5, 4, 1.2],
            'letterSpacing' => ['float', -20, 200, 0],
            'uppercase' => ['bool', false],
            'wrap' => ['bool', false],
            // shrink: the whole text gets smaller to fit; values: only the typed values do
            'fit' => ['enum', ['none', 'shrink', 'values'], 'none'],
            // Styled parts (value of an input, currency, decimals, word after the amount, exact words)
            'parts' => ['parts'],
            // Extra stroke thickness in px (any font) and a slant in degrees (italic for fonts without one)
            'thicken' => ['int', 0, 20, 0],
            'slant' => ['int', 0, 30, 0],
            'strokeColor' => ['color', ''],
            'strokeWidth' => ['int', 0, 40, 0],
            'shadowColor' => ['color', ''],
            'shadowX' => ['int', -200, 200, 0],
            'shadowY' => ['int', -200, 200, 0],
            'shadowBlur' => ['int', 0, 30, 0],
            'bgColor' => ['color', ''],
            'bgPadding' => ['int', 0, 300, 0],
            'bgRadius' => ['int', 0, 1000, 0],
        ],
        'shape' => [
            'shape' => ['enum', ['rect', 'ellipse'], 'rect'],
            'fill' => ['color', '#7c3aed'],
            'fill2' => ['color', ''],
            'gradient' => ['enum', ['none', 'vertical', 'horizontal', 'diagonal'], 'none'],
            'radius' => ['int', 0, 2000, 0],
            'stroke' => ['color', ''],
            'strokeWidth' => ['int', 0, 500, 0],
        ],
        // Pen / pencil drawing: points are 0…1000 across and down the box (x1, y1, x2, y2, …)
        'path' => [
            'points' => ['points'],
            'stroke' => ['color', '#111111'],
            'strokeWidth' => ['int', 0, 500, 6],
            'fill' => ['color', ''],
            'closed' => ['bool', false],
            'smooth' => ['bool', true],
        ],
        // bind: an image input the user may fill; empty = fixed image
        'image' => ['asset' => ['image', ''], 'bind' => ['key', '']] + self::PICTURE,
        'photo' => ['bind' => ['key', '']] + self::PICTURE,
        'video' => [
            'asset' => ['id', ''],
            'poster' => ['id', ''],
            'frameTime' => ['float', 0, 36000, 0],
        ] + self::PICTURE,
    ];

    /** @return array{width: int, height: int, background: string, fields: list<array>, layers: list<array>} */
    public static function clean(array $design): array
    {
        $fields = TemplateFields::clean($design['fields'] ?? []);
        $imageKeys = array_column(array_filter($fields, fn ($f) => $f['type'] === 'image'), 'key');
        $layers = [];
        $ids = [];

        foreach (array_slice(array_values((array) ($design['layers'] ?? [])), 0, TemplateRenderer::MAX_LAYERS) as $raw) {
            if (! is_array($raw) || ! isset(self::TYPES[$raw['type'] ?? null])) {
                continue;
            }

            $layer = self::layer($raw);

            // Photo slots / replaceable images must point at an existing image input
            if (isset($layer['bind']) && ! in_array($layer['bind'], $imageKeys, true)) {
                $layer['bind'] = '';
            }

            while (isset($ids[$layer['id']])) {
                $layer['id'] = 'L'.Str::lower(Str::random(6));
            }
            $ids[$layer['id']] = true;
            $layers[] = $layer;
        }

        return [
            'width' => self::int($design['width'] ?? 1080, 16, TemplateRenderer::MAX_SIDE),
            'height' => self::int($design['height'] ?? 1080, 16, TemplateRenderer::MAX_SIDE),
            'background' => self::color($design['background'] ?? '#ffffff') ?: '#ffffff',
            'fields' => $fields,
            'layers' => $layers,
        ];
    }

    private static function layer(array $raw): array
    {
        $type = $raw['type'];
        $id = is_string($raw['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,32}$/', $raw['id']) ? $raw['id'] : 'L'.Str::lower(Str::random(6));

        $layer = [
            'id' => $id,
            'type' => $type,
            'name' => mb_substr(trim(strip_tags((string) ($raw['name'] ?? ''))), 0, 60) ?: ucfirst($type),
        ];

        foreach (self::COMMON + self::TYPES[$type] as $key => $rule) {
            $layer[$key] = self::value($raw[$key] ?? null, $rule);
        }

        return $layer;
    }

    private static function value(mixed $value, array $rule): mixed
    {
        return match ($rule[0]) {
            'int' => self::int($value ?? $rule[3], $rule[1], $rule[2]),
            'float' => round(max($rule[1], min($rule[2], is_numeric($value) ? (float) $value : (float) $rule[3])), 2),
            'bool' => $value === null ? $rule[1] : filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'enum' => in_array($value, $rule[1], true) ? $value : $rule[2],
            'string' => $value === null ? $rule[2] : self::string($value, $rule[1], false),
            'color' => $value === null ? $rule[1] : self::color($value),
            'font' => is_string($value) && (array_key_exists($value, Fonts::BUILT_IN) || preg_match('/^asset:\d{1,10}$/', $value)) ? $value : $rule[1],
            'image' => is_string($value) && preg_match('/^(kit:[a-z0-9-]{1,40}|\d{1,10})$/', $value) ? $value : (is_int($value) ? (string) $value : ''),
            'id' => is_numeric($value) && (int) $value > 0 ? (string) (int) $value : '',
            'group' => is_string($value) && preg_match('/^G[A-Za-z0-9]{1,12}$/', $value) ? $value : '',
            'key' => is_string($value) && preg_match('/^[a-z][a-z0-9_]{0,23}$/', $value) ? $value : '',
            'parts' => self::parts($value),
            'points' => self::points($value),
        };
    }

    /** Most styled parts one text layer can have. */
    public const MAX_PARTS = 12;

    /** @return list<array{target: string, font: string, size: float, color: string, dx: int, dy: int}> */
    private static function parts(mixed $value): array
    {
        $parts = [];
        foreach (array_slice(is_array($value) ? array_values($value) : [], 0, self::MAX_PARTS) as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $target = is_string($raw['target'] ?? null) ? $raw['target'] : '';
            if (str_starts_with($target, 'text:')) {
                $words = trim(self::string(substr($target, 5), 40));
                if ($words === '') {
                    continue;
                }
                $target = 'text:'.$words;
            } elseif (! preg_match('/^value:[a-z][a-z0-9_]{0,23}$/', $target) && ! in_array($target, ['currency', 'decimals', 'after'], true)) {
                continue;
            }
            $size = is_numeric($raw['size'] ?? null) ? (float) $raw['size'] : 0.0;
            $parts[] = [
                'target' => $target,
                'font' => ($raw['font'] ?? '') === '' ? '' : self::value($raw['font'], ['font', '']),
                'size' => $size > 0 ? round(max(4, min(1000, $size)), 2) : 0.0,
                'color' => self::color($raw['color'] ?? ''),
                'dx' => self::int($raw['dx'] ?? 0, -2000, 2000),
                'dy' => self::int($raw['dy'] ?? 0, -2000, 2000),
            ];
        }

        return $parts;
    }

    /** Drawing points: whole numbers 0…1000, in pairs, at most 2000 points. @return list<int> */
    private static function points(mixed $value): array
    {
        $points = [];
        foreach (array_slice(is_array($value) ? array_values($value) : [], 0, 4000) as $n) {
            $points[] = self::int(is_numeric($n) ? $n : 0, 0, 1000);
        }

        return count($points) % 2 ? array_slice($points, 0, -1) : $points;
    }

    private static function int(mixed $value, int $min, int $max): int
    {
        return max($min, min($max, (int) round(is_numeric($value) ? (float) $value : 0)));
    }

    private static function string(mixed $value, int $max, bool $singleLine = true): string
    {
        $value = is_scalar($value) ? (string) $value : '';
        // Drop control characters except new lines
        $value = preg_replace($singleLine ? '/[\x00-\x1F\x7F]/u' : '/[\x00-\x09\x0B-\x1F\x7F]/u', '', $value) ?? '';

        return mb_substr($value, 0, $max);
    }

    public static function color(mixed $value): string
    {
        $value = strtolower(trim((string) $value));

        return preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value) ? $value : '';
    }
}
