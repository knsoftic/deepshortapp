<?php

namespace App\Rendering;

use App\Models\Asset;
use GdImage;

/**
 * Turns a design (size, background, layers) into an image with GD.
 * The same input always gives the same pixels, so every user gets an identical result.
 *
 * Layers are drawn bottom to top. Each layer is first drawn on its own transparent
 * "tile", then opacity and rotation are applied and the tile is placed on the canvas.
 */
class TemplateRenderer
{
    /** Largest canvas side an admin can design at. */
    public const MAX_SIDE = 4000;

    /** Largest side of a final image (2x / 3x exports may go past MAX_SIDE). */
    public const MAX_OUTPUT = 6000;

    /** Export sizes users can pick; each is only offered if the result fits MAX_OUTPUT. */
    public const SCALES = [1, 2, 3];

    public const MAX_LAYERS = 150;

    /** GD measures fonts in points at 96 dpi; layers use pixels. */
    private const PT_PER_PX = 0.75;

    /** @var array<string, GdImage|false> */
    private array $images = [];

    /** @var array<string, float> */
    private array $advances = [];

    /**
     * @param  array{width?: int, height?: int, background?: string, layers?: array}  $design
     * @param  array<string, string>  $values  input values keyed by input key ({{key}} in texts)
     * @param  array<string, string>  $photos  uploaded photo file paths keyed by image input key
     * @param  array{watermark?: bool|string, watermark_tag?: string, placeholders?: bool, scale?: int}  $options  watermark 'light' = softer (thumbnails)
     */
    public function render(array $design, array $values = [], array $photos = [], array $options = []): GdImage
    {
        @ini_set('memory_limit', '512M');

        $scale = (int) ($options['scale'] ?? 1);
        if ($scale > 1 && in_array($scale, self::scalesFor($design), true)) {
            $design = self::scaleDesign($design, $scale);
        }

        $width = self::clamp((int) ($design['width'] ?? 1080), 16, self::MAX_OUTPUT);
        $height = self::clamp((int) ($design['height'] ?? 1080), 16, self::MAX_OUTPUT);

        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefilledrectangle($canvas, 0, 0, $width - 1, $height - 1, self::color($canvas, $design['background'] ?? '#ffffff'));
        imagealphablending($canvas, true);

        foreach (array_slice($design['layers'] ?? [], 0, self::MAX_LAYERS) as $layer) {
            if (! is_array($layer) || ($layer['visible'] ?? true) === false) {
                continue;
            }

            $tile = match ($layer['type'] ?? '') {
                'text' => $this->textTile($layer, $values),
                'shape' => $this->shapeTile($layer),
                // An image bound to an image input shows the user's upload when there is one
                'image' => isset($photos[$layer['bind'] ?? ''])
                    ? $this->photoTile($layer, $photos[$layer['bind']], false)
                    : $this->imageTile($layer, $this->assetImage($layer['asset'] ?? null)),
                'video' => $this->imageTile($layer, $this->assetImage($layer['poster'] ?? null)),
                'photo' => $this->photoTile($layer, $photos[$layer['bind'] ?? ''] ?? null, (bool) ($options['placeholders'] ?? false)),
                'path' => $this->pathTile($layer),
                default => null,
            };

            if ($tile !== null) {
                $this->place($canvas, $tile[0], $tile[1], $layer);
            }
        }

        if ($options['watermark'] ?? false) {
            $this->watermark($canvas, (string) ($options['watermark_tag'] ?? ''), ($options['watermark'] ?? null) === 'light');
        }

        return $canvas;
    }

    /** @return list<int> the export scales (1x, 2x, 3x) that fit MAX_OUTPUT for this design */
    public static function scalesFor(array $design): array
    {
        $side = max((int) ($design['width'] ?? 1080), (int) ($design['height'] ?? 1080));

        return array_values(array_filter(self::SCALES, fn (int $s) => $side * $s <= self::MAX_OUTPUT));
    }

    /** The same design drawn $f times bigger: positions, sizes, text, borders and shadows all grow. */
    public static function scaleDesign(array $design, int $f): array
    {
        $keys = ['x', 'y', 'w', 'h', 'size', 'letterSpacing', 'strokeWidth', 'shadowX', 'shadowY', 'shadowBlur', 'bgPadding', 'bgRadius', 'radius', 'blur', 'thicken'];
        $design['width'] = (int) ($design['width'] ?? 1080) * $f;
        $design['height'] = (int) ($design['height'] ?? 1080) * $f;

        foreach ($design['layers'] ?? [] as $i => $layer) {
            foreach ($keys as $key) {
                if (isset($layer[$key]) && is_numeric($layer[$key])) {
                    $design['layers'][$i][$key] = is_float($layer[$key]) ? $layer[$key] * $f : (int) $layer[$key] * $f;
                }
            }
            // Styled parts: their own size, gap and shift grow too
            foreach ((array) ($layer['parts'] ?? []) as $j => $part) {
                foreach (['size', 'dx', 'dy'] as $key) {
                    if (is_array($part) && isset($part[$key]) && is_numeric($part[$key])) {
                        $design['layers'][$i]['parts'][$j][$key] = $part[$key] * $f;
                    }
                }
            }
        }

        return $design;
    }

    public function encode(GdImage $image, string $format = 'png', int $quality = 92): string
    {
        ob_start();

        if ($format === 'jpg') {
            $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
            imagefilledrectangle($flat, 0, 0, imagesx($image) - 1, imagesy($image) - 1, imagecolorallocate($flat, 255, 255, 255));
            imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
            imageinterlace($flat, true);
            imagejpeg($flat, null, max(30, min(100, $quality)));
        } else {
            imagesavealpha($image, true);
            imagepng($image, null, 6);
        }

        return (string) ob_get_clean();
    }

    /** Smaller copy for previews and thumbnails. */
    public function scaleTo(GdImage $image, int $maxWidth): GdImage
    {
        $w = imagesx($image);
        $h = imagesy($image);

        if ($w <= $maxWidth) {
            return $image;
        }

        $nh = max(1, (int) round($h * $maxWidth / $w));
        $small = self::newTile($maxWidth, $nh);
        imagealphablending($small, false);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $maxWidth, $nh, $w, $h);

        return $small;
    }

    /* ---------------------------------------------------------------------
     | Placing a tile: opacity, rotation, composite
     * ------------------------------------------------------------------- */

    private function place(GdImage $canvas, GdImage $tile, int $pad, array $layer): void
    {
        $opacity = self::clamp((int) ($layer['opacity'] ?? 100), 0, 100);

        if ($opacity === 0) {
            return;
        }

        if ($opacity < 100) {
            imagealphablending($tile, false);
            imagefilter($tile, IMG_FILTER_COLORIZE, 0, 0, 0, (int) round(127 * (1 - $opacity / 100)));
        }

        $x = (int) ($layer['x'] ?? 0) - $pad;
        $y = (int) ($layer['y'] ?? 0) - $pad;
        $rotation = fmod((float) ($layer['rotation'] ?? 0), 360);

        if (abs($rotation) > 0.01) {
            $tw = imagesx($tile);
            $th = imagesy($tile);
            // The default bilinear mode mixes the transparent background into a faint box
            imagesetinterpolation($tile, IMG_BICUBIC);
            $tile = imagerotate($tile, -$rotation, imagecolorallocatealpha($tile, 0, 0, 0, 127));
            imagesavealpha($tile, true);
            $x += (int) floor(($tw - imagesx($tile)) / 2);
            $y += (int) floor(($th - imagesy($tile)) / 2);
        }

        imagealphablending($canvas, true);
        imagecopy($canvas, $tile, $x, $y, 0, 0, imagesx($tile), imagesy($tile));
    }

    /* ---------------------------------------------------------------------
     | Text
     * ------------------------------------------------------------------- */

    /** @return array{0: GdImage, 1: int}|null */
    private function textTile(array $layer, array $values): ?array
    {
        if ($this->isRich($layer)) {
            return $this->richTextTile($layer, $values);
        }

        $w = self::clamp((int) ($layer['w'] ?? 200), 1, self::MAX_OUTPUT);
        $h = self::clamp((int) ($layer['h'] ?? 60), 1, self::MAX_OUTPUT);

        $text = TemplateFields::fill((string) ($layer['text'] ?? ''), $values);
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $text);
        if (! empty($layer['uppercase'])) {
            $text = mb_strtoupper($text);
        }
        if (trim($text) === '') {
            return null;
        }

        $font = Fonts::path((string) ($layer['font'] ?? 'sans'));
        $size = self::clampF((float) ($layer['size'] ?? 32), 4, 1000);
        $lineHeight = self::clampF((float) ($layer['lineHeight'] ?? 1.2), 0.5, 4);
        $spacing = self::clampF((float) ($layer['letterSpacing'] ?? 0), -20, 200);
        $maxWidth = ! empty($layer['wrap']) ? $w : null;

        $lines = $this->layoutLines($text, $font, $size, $spacing, $maxWidth);

        if (($layer['fit'] ?? 'none') === 'shrink') {
            while ($size > 6 && (self::widest($lines) > $w || count($lines) * $size * $lineHeight > $h)) {
                $size = max(6, $size - max(1, $size * 0.04));
                $lines = $this->layoutLines($text, $font, $size, $spacing, $maxWidth);
            }
        }

        $pt = $size * self::PT_PER_PX;
        $box = imagettfbbox($pt, 0, $font, 'ÀHgjy|');
        $ascent = -$box[7];
        $descent = $box[1];
        $lh = $size * $lineHeight;
        $blockH = $lh * count($lines);

        // Limits are 3x the editor's, so 3x exports keep their outlines and shadows
        $strokeWidth = self::clamp((int) ($layer['strokeWidth'] ?? 0), 0, 120);
        $blur = self::clamp((int) ($layer['shadowBlur'] ?? 0), 0, 90);
        $sx = self::clamp((int) ($layer['shadowX'] ?? 0), -600, 600);
        $sy = self::clamp((int) ($layer['shadowY'] ?? 0), -600, 600);
        $bgPad = self::clamp((int) ($layer['bgPadding'] ?? 0), 0, 900);
        $pad = (int) ceil($size + $strokeWidth + $blur + max(abs($sx), abs($sy)) + $bgPad + self::clamp((int) ($layer['thicken'] ?? 0), 0, 60));

        $tile = self::newTile($w + 2 * $pad, $h + 2 * $pad);

        $top = match ($layer['valign'] ?? 'top') {
            'middle' => ($h - $blockH) / 2,
            'bottom' => $h - $blockH,
            default => 0,
        };

        // Position every line once; all passes (background, shadow, outline, fill) reuse it.
        $placed = [];
        foreach ($lines as $i => [$line, $lineWidth]) {
            $x = match ($layer['align'] ?? 'left') {
                'center' => ($w - $lineWidth) / 2,
                'right' => $w - $lineWidth,
                default => 0,
            };
            $baseline = $top + $i * $lh + ($lh - ($ascent + $descent)) / 2 + $ascent;
            $placed[] = [$line, $pad + $x, $pad + $baseline, $lineWidth];
        }

        $left = min(array_map(fn ($p) => $p[1], $placed));
        $right = max(array_map(fn ($p) => $p[1] + $p[3], $placed));
        $draw = fn (GdImage $t, ?int $color, int $dx, int $dy) => $this->drawLines($t, $placed, $font, $pt, $spacing, (int) $color, $dx, $dy);
        $this->paintText($tile, $layer, $draw, $left, $right, $top, $blockH, $pad, self::color($tile, $layer['color'] ?? '#111111'));

        return [$tile, $pad];
    }

    /**
     * Everything around the letters, in order: background pill, shadow, outline, extra
     * thickness, the letters, then the slant. $draw(tile, colour, dx, dy) draws all the text;
     * a null colour (styled parts) draws every part in its own colour.
     */
    private function paintText(GdImage $tile, array $layer, callable $draw, float $left, float $right, float $top, float $blockH, int $pad, ?int $fill): void
    {
        $strokeWidth = self::clamp((int) ($layer['strokeWidth'] ?? 0), 0, 120);
        $blur = self::clamp((int) ($layer['shadowBlur'] ?? 0), 0, 90);
        $sx = self::clamp((int) ($layer['shadowX'] ?? 0), -600, 600);
        $sy = self::clamp((int) ($layer['shadowY'] ?? 0), -600, 600);
        $bgPad = self::clamp((int) ($layer['bgPadding'] ?? 0), 0, 900);
        $thicken = self::clamp((int) ($layer['thicken'] ?? 0), 0, 60);
        $slant = self::clampF((float) ($layer['slant'] ?? 0), 0, 30);

        // Background pill that follows the text size (labels, badges, highlights)
        if (! empty($layer['bgColor']) && self::alphaOf($layer['bgColor']) < 127) {
            $bw = (int) round($right - $left + 2 * $bgPad);
            $bh = (int) round($blockH + 2 * $bgPad);
            $pill = $this->fillTile(max(1, $bw), max(1, $bh), 'rect', (int) ($layer['bgRadius'] ?? 0), $layer['bgColor'], '', 'none');
            imagecopy($tile, $pill, (int) round($left - $bgPad), (int) round($pad + $top - $bgPad), 0, 0, $bw, $bh);
        }

        // Slanted (italic) text is drawn on its own tile, then sheared; the pill stays straight
        $target = $slant > 0 ? self::newTile(imagesx($tile), imagesy($tile)) : $tile;

        // Soft shadow: the text drawn in a small disk of offsets with low alpha
        if (! empty($layer['shadowColor']) && ($sx || $sy || $blur)) {
            $offsets = [[0, 0]];
            for ($r = 1; $r <= $blur; $r++) {
                for ($a = 0; $a < 8; $a++) {
                    $offsets[] = [(int) round(cos($a * M_PI / 4) * $r), (int) round(sin($a * M_PI / 4) * $r)];
                }
            }
            $shadow = self::withAlpha($layer['shadowColor'], count($offsets) > 1 ? 1 / sqrt(count($offsets)) : 1);
            $color = self::color($target, $shadow);
            foreach ($offsets as [$ox, $oy]) {
                $draw($target, $color, $sx + $ox, $sy + $oy);
            }
        }

        // Outline
        if ($strokeWidth > 0 && ! empty($layer['strokeColor'])) {
            $color = self::color($target, $layer['strokeColor']);
            $steps = max(16, $strokeWidth * 8);
            for ($i = 0; $i < $steps; $i++) {
                $angle = 2 * M_PI * $i / $steps;
                $draw($target, $color, (int) round(cos($angle) * $strokeWidth), (int) round(sin($angle) * $strokeWidth));
            }
        }

        // Thicker letters (any font): the text drawn around itself in its own colour
        if ($thicken > 0) {
            foreach (array_unique([$thicken, (int) ceil($thicken / 2)]) as $r) {
                $steps = max(12, $r * 8);
                for ($i = 0; $i < $steps; $i++) {
                    $angle = 2 * M_PI * $i / $steps;
                    $draw($target, $fill, (int) round(cos($angle) * $r), (int) round(sin($angle) * $r));
                }
            }
        }

        $draw($target, $fill, 0, 0);

        if ($slant > 0) {
            $sheared = self::shear($target, $slant, $pad + $top + $blockH / 2);
            imagealphablending($tile, true);
            imagecopy($tile, $sheared, 0, 0, 0, 0, imagesx($tile), imagesy($tile));
        }
    }

    /** Leans everything right by $degrees around row $cy (rows above move right, rows below left). */
    private static function shear(GdImage $src, float $degrees, float $cy): GdImage
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $out = self::newTile($w, $h);
        imagealphablending($out, false);
        $t = tan(deg2rad($degrees));
        for ($y = 0; $y < $h; $y++) {
            $shift = (int) round($t * ($cy - $y));
            $len = $w - abs($shift);
            if ($len > 0) {
                imagecopy($out, $src, max(0, $shift), $y, max(0, -$shift), $y, $len, 1);
            }
        }
        imagealphablending($out, true);

        return $out;
    }

    /* ---------------------------------------------------------------------
     | Text with styled parts
     |
     | A part restyles some of the letters of a text layer: the value of one input
     | ("value:name"), the currency before an amount (Rs, PKR, $), its decimals (.25),
     | the word after it (/-, only) or exact words ("text:Total"). Each part may have its
     | own font, size and colour, a gap before it (dx) and a shift up or down (dy). It stays
     | in the same line, so a longer value pushes what follows instead of running over it.
     * ------------------------------------------------------------------- */

    private function isRich(array $layer): bool
    {
        if (! empty($layer['parts']) && is_array($layer['parts'])) {
            return true;
        }

        return ($layer['fit'] ?? 'none') === 'values' && preg_match(TemplateFields::TOKEN, (string) ($layer['text'] ?? '')) === 1;
    }

    /** @return array{0: GdImage, 1: int}|null */
    private function richTextTile(array $layer, array $values): ?array
    {
        $w = self::clamp((int) ($layer['w'] ?? 200), 1, self::MAX_OUTPUT);
        $h = self::clamp((int) ($layer['h'] ?? 60), 1, self::MAX_OUTPUT);

        [$chars, $origin] = self::chars($layer, $values);
        if (trim(implode('', $chars)) === '') {
            return null;
        }

        $baseFont = (string) ($layer['font'] ?? 'sans');
        $baseSize = self::clampF((float) ($layer['size'] ?? 32), 4, 1000);
        $lineHeight = self::clampF((float) ($layer['lineHeight'] ?? 1.2), 0.5, 4);
        $spacing = self::clampF((float) ($layer['letterSpacing'] ?? 0), -20, 200);
        $maxWidth = ! empty($layer['wrap']) ? $w : null;
        $color = (string) ($layer['color'] ?? '#111111');

        $parts = array_values(array_filter((array) ($layer['parts'] ?? []), 'is_array'));
        $styles = [-1 => ['font' => Fonts::path($baseFont), 'size' => $baseSize, 'color' => $color, 'dx' => 0, 'dy' => 0]];
        foreach ($parts as $i => $p) {
            $styles[$i] = [
                'font' => Fonts::path(($p['font'] ?? '') !== '' ? (string) $p['font'] : $baseFont),
                'size' => (float) ($p['size'] ?? 0) > 0 ? self::clampF((float) $p['size'], 4, 1000) : $baseSize,
                'color' => ($p['color'] ?? '') !== '' ? (string) $p['color'] : $color,
                'dx' => self::clamp((int) ($p['dx'] ?? 0), -3000, 3000),
                'dy' => self::clamp((int) ($p['dy'] ?? 0), -3000, 3000),
            ];
        }

        $lines = self::runLines($chars, $origin, self::partsOf($chars, $origin, $parts));

        // Long text: shrink only the typed values first ("values"), or everything ("shrink")
        $fit = $layer['fit'] ?? 'none';
        $all = $vals = 1.0;
        $layout = $this->layoutRuns($lines, $styles, $all, $vals, $spacing, $maxWidth, $lineHeight);
        if ($fit === 'values') {
            while ($vals > 0.3 && $layout['width'] > $w) {
                $vals -= 0.04;
                $layout = $this->layoutRuns($lines, $styles, $all, $vals, $spacing, $maxWidth, $lineHeight);
            }
        }
        while ($fit !== 'none' && $baseSize * $all > 6 && ($layout['width'] > $w || ($fit === 'shrink' && $layout['height'] > $h))) {
            $all *= 0.96;
            $layout = $this->layoutRuns($lines, $styles, $all, $vals, $spacing, $maxWidth, $lineHeight);
        }

        $strokeWidth = self::clamp((int) ($layer['strokeWidth'] ?? 0), 0, 120);
        $blur = self::clamp((int) ($layer['shadowBlur'] ?? 0), 0, 90);
        $shadow = max(abs(self::clamp((int) ($layer['shadowX'] ?? 0), -600, 600)), abs(self::clamp((int) ($layer['shadowY'] ?? 0), -600, 600)));
        $bgPad = self::clamp((int) ($layer['bgPadding'] ?? 0), 0, 900);
        $biggest = max(array_map(fn ($s) => $s['size'], $styles)) * $all;
        $moves = max(array_map(fn ($s) => abs($s['dx']) + abs($s['dy']), $styles)) * $all;
        $pad = (int) ceil($biggest + $strokeWidth + $blur + $shadow + $bgPad + $moves + self::clamp((int) ($layer['thicken'] ?? 0), 0, 60));

        $tile = self::newTile($w + 2 * $pad, $h + 2 * $pad);
        $blockH = $layout['height'];
        $top = match ($layer['valign'] ?? 'top') {
            'middle' => ($h - $blockH) / 2,
            'bottom' => $h - $blockH,
            default => 0,
        };

        $placed = [];
        $left = PHP_FLOAT_MAX;
        $right = -PHP_FLOAT_MAX;
        $y = $top;
        foreach ($layout['lines'] as $line) {
            $x = match ($layer['align'] ?? 'left') {
                'center' => ($w - $line['width']) / 2,
                'right' => $w - $line['width'],
                default => 0,
            };
            $baseline = $y + ($line['lh'] - ($line['ascent'] + $line['descent'])) / 2 + $line['ascent'];
            $placed[] = [$line['pieces'], $pad + $x - $line['start'], $pad + $baseline];
            if ($line['pieces'] !== []) {
                $left = min($left, $pad + $x);
                $right = max($right, $pad + $x + $line['width']);
            }
            $y += $line['lh'];
        }
        if ($left > $right) {
            return null;
        }

        $draw = fn (GdImage $t, ?int $c, int $dx, int $dy) => $this->drawRuns($t, $placed, $c, $dx, $dy, $spacing);
        $this->paintText($tile, $layer, $draw, $left, $right, $top, $blockH, $pad, null);

        return [$tile, $pad];
    }

    /**
     * The letters of a text with the input each one came from.
     *
     * @return array{0: list<string>, 1: list<?string>} [characters, input key or null per character]
     */
    private static function chars(array $layer, array $values): array
    {
        $chars = $origin = [];
        $pieces = preg_split(TemplateFields::TOKEN, (string) ($layer['text'] ?? ''), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        foreach ($pieces as $i => $piece) {
            $key = $i % 2 === 1 ? $piece : null;
            $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $key !== null ? (string) ($values[$key] ?? '') : $piece);
            if (! empty($layer['uppercase'])) {
                $text = mb_strtoupper($text);
            }
            foreach (mb_str_split($text) as $c) {
                $chars[] = $c;
                $origin[] = $key;
            }
        }

        return [$chars, $origin];
    }

    /**
     * Which part styles each character (-1 = the layer's own style). Later parts win.
     *
     * @return list<int>
     */
    private static function partsOf(array $chars, array $origin, array $parts): array
    {
        $of = array_fill(0, count($chars), -1);
        $string = implode('', $chars);
        $mark = function (int $from, int $length, int $part) use (&$of) {
            for ($j = max(0, $from); $j < $from + $length && $j < count($of); $j++) {
                $of[$j] = $part;
            }
        };

        // Amounts: 1,000 · 1000.25 · 25 (character positions)
        $numbers = [];
        if (preg_match_all('/\d[\d,]*(?:\.\d+)?/u', $string, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$number, $byte]) {
                $numbers[] = [mb_strlen(substr($string, 0, $byte)), mb_strlen($number), $number];
            }
        }
        $isSpace = fn (int $j) => isset($chars[$j]) && ($chars[$j] === ' ');
        $hasDigit = fn (int $from, int $to) => preg_match('/\d/', implode('', array_slice($chars, $from, $to - $from + 1))) === 1;

        foreach ($parts as $i => $p) {
            $target = (string) ($p['target'] ?? '');
            if (str_starts_with($target, 'value:')) {
                $key = substr($target, 6);
                foreach ($origin as $j => $k) {
                    if ($k === $key) {
                        $of[$j] = $i;
                    }
                }
            } elseif (str_starts_with($target, 'text:')) {
                $needle = mb_strtolower(substr($target, 5));
                $hay = mb_strtolower($string);
                $len = mb_strlen($needle);
                for ($at = 0; $len > 0 && ($found = mb_strpos($hay, $needle, $at)) !== false; $at = $found + $len) {
                    $mark($found, $len, $i);
                }
            } else {
                foreach ($numbers as [$start, $len, $number]) {
                    if ($target === 'decimals' && ($dot = strpos($number, '.')) !== false) {
                        $mark($start + $dot, $len - $dot, $i);
                    } elseif ($target === 'currency') {
                        // The word just before the amount: "Rs 1,000", "PKR 500", "$20", "Rs.300"
                        for ($e = $start - 1; $isSpace($e); $e--);
                        for ($s = $e; $s > 0 && isset($chars[$s - 1]) && ! in_array($chars[$s - 1], [' ', "\n"], true); $s--);
                        if ($e >= 0 && $chars[$e] !== "\n" && ! $hasDigit($s, $e)) {
                            $mark($s, $e - $s + 1, $i);
                        }
                    } elseif ($target === 'after') {
                        // The word just after the amount: "1,000 /-", "500 only"
                        for ($s = $start + $len; $isSpace($s); $s++);
                        for ($e = $s; isset($chars[$e + 1]) && ! in_array($chars[$e + 1], [' ', "\n"], true); $e++);
                        if (isset($chars[$s]) && $chars[$s] !== "\n" && ! $hasDigit($s, $e)) {
                            $mark($s, $e - $s + 1, $i);
                        }
                    }
                }
            }
        }

        return $of;
    }

    /**
     * Lines of runs: neighbouring letters with the same style. A run that starts a part
     * carries that part's gap. Spaces at both ends of a line are dropped (as in plain text).
     *
     * @return list<list<array{text: string, style: int, value: bool, gap: bool}>>
     */
    private static function runLines(array $chars, array $origin, array $partOf): array
    {
        $lines = [[]];
        foreach ($chars as $j => $c) {
            if ($c === "\n") {
                $lines[] = [];

                continue;
            }
            $style = $partOf[$j];
            $value = $origin[$j] !== null;
            $starts = $style >= 0 && ($j === 0 || $partOf[$j - 1] !== $style || $chars[$j - 1] === "\n");
            $n = count($lines) - 1;
            $last = count($lines[$n]) - 1;
            if ($last >= 0 && ! $starts && $lines[$n][$last]['style'] === $style && $lines[$n][$last]['value'] === $value) {
                $lines[$n][$last]['text'] .= $c;
            } else {
                $lines[$n][] = ['text' => $c, 'style' => $style, 'value' => $value, 'gap' => $starts];
            }
        }

        foreach ($lines as $n => $line) {
            while ($line !== [] && ltrim($line[0]['text'], ' ') === '') {
                array_shift($line);
            }
            while ($line !== [] && rtrim($line[count($line) - 1]['text'], ' ') === '') {
                array_pop($line);
            }
            if ($line !== []) {
                $line[0]['text'] = ltrim($line[0]['text'], ' ');
                $line[count($line) - 1]['text'] = rtrim($line[count($line) - 1]['text'], ' ');
            }
            $lines[$n] = $line;
        }

        return $lines;
    }

    /**
     * Sizes every run (× $all, typed values also × $vals), wraps lines when $maxWidth is set
     * and measures each line: ink width, line height and where its ink starts.
     *
     * @return array{lines: list<array{pieces: list<array>, width: float, start: float, lh: float, ascent: float, descent: float}>, width: float, height: float}
     */
    private function layoutRuns(array $lines, array $styles, float $all, float $vals, float $spacing, ?int $maxWidth, float $lineHeight): array
    {
        $out = [];
        $widest = $height = 0.0;
        $base = $styles[-1];

        foreach ($lines as $runs) {
            $pieces = [];
            foreach ($runs as $run) {
                $st = $styles[$run['style']] ?? $base;
                $size = $st['size'] * $all * ($run['value'] ? $vals : 1);
                $pt = $size * self::PT_PER_PX;
                $texts = $maxWidth === null ? [$run['text']] : (preg_split('/( +)/', $run['text'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: []);
                foreach ($texts as $k => $text) {
                    $pieces[] = [
                        'text' => $text, 'font' => $st['font'], 'pt' => $pt, 'size' => $size, 'color' => $st['color'],
                        'gap' => $k === 0 && $run['gap'] ? $st['dx'] * $all : 0.0, 'dy' => $st['dy'] * $all,
                        'adv' => $this->runAdvance($text, $st['font'], $pt, $spacing), 'space' => trim($text) === '',
                    ];
                }
            }

            $rows = [$pieces];
            if ($maxWidth !== null) {
                $rows = [[]];
                $rowW = 0.0;
                foreach ($pieces as $p) {
                    $r = count($rows) - 1;
                    if ($p['space'] && $rows[$r] === []) {
                        continue;
                    }
                    $pw = $p['gap'] + $p['adv'];
                    if (! $p['space'] && $rows[$r] !== [] && $rowW + $pw > $maxWidth) {
                        while ($rows[$r] !== [] && end($rows[$r])['space']) {
                            array_pop($rows[$r]);
                        }
                        $rows[] = [$p];
                        $rowW = $pw;

                        continue;
                    }
                    $rows[$r][] = $p;
                    $rowW += $pw;
                }
                $r = count($rows) - 1;
                while ($rows[$r] !== [] && end($rows[$r])['space']) {
                    array_pop($rows[$r]);
                }
            }

            foreach ($rows as $row) {
                $tallest = null;
                $sum = 0.0;
                foreach ($row as $p) {
                    $sum += $p['gap'] + $p['adv'];
                    if ($tallest === null || $p['size'] > $tallest['size']) {
                        $tallest = $p;
                    }
                }
                $font = $tallest['font'] ?? $base['font'];
                $size = $tallest['size'] ?? $base['size'] * $all;
                $metrics = imagettfbbox($size * self::PT_PER_PX, 0, $font, 'ÀHgjy|');
                $start = $width = 0.0;
                if ($row !== []) {
                    $first = imagettfbbox($row[0]['pt'], 0, $row[0]['font'], $row[0]['text']);
                    $lastPiece = $row[count($row) - 1];
                    $last = imagettfbbox($lastPiece['pt'], 0, $lastPiece['font'], $lastPiece['text']);
                    $start = (float) $first[0];
                    $width = $sum - $start - ($lastPiece['adv'] - $last[2]);
                }
                $lh = $size * $lineHeight;
                $out[] = ['pieces' => $row, 'width' => $width, 'start' => $start, 'lh' => $lh, 'ascent' => (float) -$metrics[7], 'descent' => (float) $metrics[1]];
                $widest = max($widest, $width);
                $height += $lh;
            }
        }

        return ['lines' => $out, 'width' => $widest, 'height' => $height];
    }

    /** Pen movement of a run of letters (with letter spacing after every letter). */
    private function runAdvance(string $text, string $font, float $pt, float $spacing): float
    {
        if ($text === '') {
            return 0.0;
        }
        if ($spacing != 0) {
            $chars = mb_str_split($text);
            $width = 0.0;
            foreach ($chars as $char) {
                $width += $this->advance($char, $font, $pt);
            }

            return $width + $spacing * count($chars);
        }

        $key = "{$font}|{$pt}|{$text}|run";
        if (! isset($this->advances[$key])) {
            $with = imagettfbbox($pt, 0, $font, "x{$text}x");
            $without = imagettfbbox($pt, 0, $font, 'xx');
            $this->advances[$key] = (float) (($with[2] - $with[0]) - ($without[2] - $without[0]));
        }

        return $this->advances[$key];
    }

    /** @param  list<array{0: list<array>, 1: float, 2: float}>  $placed  [pieces, pen start x, baseline] per line */
    private function drawRuns(GdImage $tile, array $placed, ?int $color, int $dx, int $dy, float $spacing): void
    {
        foreach ($placed as [$pieces, $x, $baseline]) {
            $pen = $x;
            foreach ($pieces as $p) {
                $pen += $p['gap'];
                $c = $color ?? self::color($tile, $p['color']);
                $y = (int) round($baseline + $p['dy'] + $dy);
                if ($spacing == 0) {
                    imagettftext($tile, $p['pt'], 0, (int) round($pen + $dx), $y, $c, $p['font'], $p['text']);
                } else {
                    $cx = $pen;
                    foreach (mb_str_split($p['text']) as $char) {
                        imagettftext($tile, $p['pt'], 0, (int) round($cx + $dx), $y, $c, $p['font'], $char);
                        $cx += $this->advance($char, $p['font'], $p['pt']) + $spacing;
                    }
                }
                $pen += $p['adv'];
            }
        }
    }

    private function drawLines(GdImage $tile, array $placed, string $font, float $pt, float $spacing, int $color, int $dx, int $dy): void
    {
        foreach ($placed as [$line, $x, $baseline]) {
            if ($spacing == 0) {
                $box = imagettfbbox($pt, 0, $font, $line);
                imagettftext($tile, $pt, 0, (int) round($x - $box[0] + $dx), (int) round($baseline + $dy), $color, $font, $line);

                continue;
            }

            $cx = $x;
            foreach (mb_str_split($line) as $char) {
                imagettftext($tile, $pt, 0, (int) round($cx + $dx), (int) round($baseline + $dy), $color, $font, $char);
                $cx += $this->advance($char, $font, $pt) + $spacing;
            }
        }
    }

    /** @return list<array{0: string, 1: float}> lines with their widths */
    private function layoutLines(string $text, string $font, float $size, float $spacing, ?int $maxWidth): array
    {
        $pt = $size * self::PT_PER_PX;
        $lines = [];

        foreach (explode("\n", $text) as $paragraph) {
            $paragraph = trim($paragraph);

            if ($maxWidth === null || $paragraph === '') {
                $lines[] = [$paragraph, $this->measure($paragraph, $font, $pt, $spacing)];

                continue;
            }

            $current = '';
            foreach (preg_split('/ +/', $paragraph) as $word) {
                $candidate = $current === '' ? $word : "{$current} {$word}";

                if ($this->measure($candidate, $font, $pt, $spacing) <= $maxWidth || $current === '') {
                    $current = $candidate;
                } else {
                    $lines[] = [$current, $this->measure($current, $font, $pt, $spacing)];
                    $current = $word;
                }

                // A single word longer than the box is broken by characters
                while ($this->measure($current, $font, $pt, $spacing) > $maxWidth && mb_strlen($current) > 1) {
                    $cut = mb_strlen($current) - 1;
                    while ($cut > 1 && $this->measure(mb_substr($current, 0, $cut), $font, $pt, $spacing) > $maxWidth) {
                        $cut--;
                    }
                    $lines[] = [mb_substr($current, 0, $cut), $this->measure(mb_substr($current, 0, $cut), $font, $pt, $spacing)];
                    $current = mb_substr($current, $cut);
                }
            }
            $lines[] = [$current, $this->measure($current, $font, $pt, $spacing)];
        }

        return $lines;
    }

    private function measure(string $text, string $font, float $pt, float $spacing): float
    {
        if ($text === '') {
            return 0;
        }

        if ($spacing == 0) {
            $box = imagettfbbox($pt, 0, $font, $text);

            return (float) ($box[2] - $box[0]);
        }

        $chars = mb_str_split($text);
        $width = 0;
        foreach ($chars as $char) {
            $width += $this->advance($char, $font, $pt);
        }

        return $width + $spacing * (count($chars) - 1);
    }

    /** Horizontal advance of one character (bearings cancelled out with "x" guards). */
    private function advance(string $char, string $font, float $pt): float
    {
        $key = "{$font}|{$pt}|{$char}";

        if (! isset($this->advances[$key])) {
            $with = imagettfbbox($pt, 0, $font, "x{$char}x");
            $without = imagettfbbox($pt, 0, $font, 'xx');
            $this->advances[$key] = (float) (($with[2] - $with[0]) - ($without[2] - $without[0]));
        }

        return $this->advances[$key];
    }

    private static function widest(array $lines): float
    {
        return $lines ? max(array_map(fn ($l) => $l[1], $lines)) : 0;
    }

    /* ---------------------------------------------------------------------
     | Drawings (pen and pencil)
     |
     | Points are stored as 0…1000 across and down the layer's box, so a drawing
     | stretches with its box. Drawn 3x bigger and scaled down for smooth edges.
     * ------------------------------------------------------------------- */

    /** @return array{0: GdImage, 1: int}|null */
    private function pathTile(array $layer): ?array
    {
        $w = self::clamp((int) ($layer['w'] ?? 100), 1, self::MAX_OUTPUT);
        $h = self::clamp((int) ($layer['h'] ?? 100), 1, self::MAX_OUTPUT);
        $flat = array_values(array_filter((array) ($layer['points'] ?? []), 'is_numeric'));
        if (count($flat) < 4) {
            return null;
        }
        $width = self::clamp((int) ($layer['strokeWidth'] ?? 6), 0, 1500);
        $stroke = (string) ($layer['stroke'] ?? '');
        $fill = (string) ($layer['fill'] ?? '');
        $closed = ! empty($layer['closed']);
        $pad = (int) ceil($width / 2) + 2;
        $ss = max(1, min(3, intdiv(9000, max($w, $h) + 2 * $pad)));

        $points = [];
        for ($i = 0; $i + 1 < count($flat); $i += 2) {
            $points[] = [($pad + $flat[$i] / 1000 * $w) * $ss, ($pad + $flat[$i + 1] / 1000 * $h) * $ss];
        }
        if (! empty($layer['smooth']) && count($points) > 2) {
            $points = self::smooth($points, $closed);
        }

        $bw = ($w + 2 * $pad) * $ss;
        $bh = ($h + 2 * $pad) * $ss;
        $big = imagecreatetruecolor($bw, $bh);
        imagealphablending($big, false);
        imagesavealpha($big, true);
        // Transparent in the stroke's own colour, so scaling down leaves no dark fringe
        [$r, $g, $b] = self::rgba($stroke !== '' ? $stroke : ($fill !== '' ? $fill : '#000000'));
        imagefilledrectangle($big, 0, 0, $bw - 1, $bh - 1, imagecolorallocatealpha($big, $r, $g, $b, 127));
        imagealphablending($big, true);

        if ($fill !== '' && $closed && count($points) > 2 && self::alphaOf($fill) < 127) {
            imagefilledpolygon($big, array_merge(...array_map(fn ($p) => [(int) round($p[0]), (int) round($p[1])], $points)), self::color($big, $fill));
        }
        if ($stroke !== '' && $width > 0 && self::alphaOf($stroke) < 127) {
            $color = self::color($big, $stroke);
            $t = max(1, (int) round($width * $ss));
            imagesetthickness($big, $t);
            $segments = $closed ? [...$points, $points[0]] : $points;
            for ($i = 1; $i < count($segments); $i++) {
                imageline($big, (int) round($segments[$i - 1][0]), (int) round($segments[$i - 1][1]), (int) round($segments[$i][0]), (int) round($segments[$i][1]), $color);
            }
            imagesetthickness($big, 1);
            // Round ends and joins
            if ($t > 2) {
                foreach ($points as [$px, $py]) {
                    imagefilledellipse($big, (int) round($px), (int) round($py), $t, $t, $color);
                }
            }
        }

        $tile = self::newTile($w + 2 * $pad, $h + 2 * $pad);
        imagealphablending($tile, false);
        imagecopyresampled($tile, $big, 0, 0, 0, 0, $w + 2 * $pad, $h + 2 * $pad, $bw, $bh);
        imagealphablending($tile, true);

        return [$tile, $pad];
    }

    /** Catmull-Rom curve through the points (pencil strokes look hand drawn, not jagged). */
    private static function smooth(array $points, bool $closed): array
    {
        $n = count($points);
        $out = [];
        $at = fn (int $i) => $points[$closed ? ($i % $n + $n) % $n : max(0, min($n - 1, $i))];
        $last = $closed ? $n : $n - 1;
        for ($i = 0; $i < $last; $i++) {
            [$p0, $p1, $p2, $p3] = [$at($i - 1), $at($i), $at($i + 1), $at($i + 2)];
            $len = hypot($p2[0] - $p1[0], $p2[1] - $p1[1]);
            $steps = max(1, min(12, (int) ceil($len / 6)));
            for ($s = 0; $s < $steps; $s++) {
                $t = $s / $steps;
                $t2 = $t * $t;
                $t3 = $t2 * $t;
                $out[] = [
                    0.5 * ((2 * $p1[0]) + (-$p0[0] + $p2[0]) * $t + (2 * $p0[0] - 5 * $p1[0] + 4 * $p2[0] - $p3[0]) * $t2 + (-$p0[0] + 3 * $p1[0] - 3 * $p2[0] + $p3[0]) * $t3),
                    0.5 * ((2 * $p1[1]) + (-$p0[1] + $p2[1]) * $t + (2 * $p0[1] - 5 * $p1[1] + 4 * $p2[1] - $p3[1]) * $t2 + (-$p0[1] + 3 * $p1[1] - 3 * $p2[1] + $p3[1]) * $t3),
                ];
            }
        }
        if (! $closed) {
            $out[] = $points[$n - 1];
        }

        return $out;
    }

    /* ---------------------------------------------------------------------
     | Shapes
     * ------------------------------------------------------------------- */

    /** @return array{0: GdImage, 1: int}|null */
    private function shapeTile(array $layer): ?array
    {
        $w = self::clamp((int) ($layer['w'] ?? 100), 1, self::MAX_OUTPUT);
        $h = self::clamp((int) ($layer['h'] ?? 100), 1, self::MAX_OUTPUT);
        $shape = ($layer['shape'] ?? 'rect') === 'ellipse' ? 'ellipse' : 'rect';
        $radius = self::clamp((int) ($layer['radius'] ?? 0), 0, 2000);
        $fill = (string) ($layer['fill'] ?? '#7c3aed');
        $fill2 = ($layer['gradient'] ?? 'none') !== 'none' ? (string) ($layer['fill2'] ?? '') : '';
        $stroke = (string) ($layer['stroke'] ?? '');
        $strokeWidth = self::clamp((int) ($layer['strokeWidth'] ?? 0), 0, 1500);

        $hasFill = self::alphaOf($fill) < 127 || ($fill2 !== '' && self::alphaOf($fill2) < 127);
        $hasStroke = $strokeWidth > 0 && $stroke !== '' && self::alphaOf($stroke) < 127;

        if (! $hasFill && ! $hasStroke) {
            return null;
        }

        if (! $hasStroke) {
            return [$this->fillTile($w, $h, $shape, $radius, $fill, $fill2, $layer['gradient'] ?? 'none'), 0];
        }

        // Border: a ring in the stroke colour, then the fill drawn inside it
        $tile = self::newTile($w, $h);
        imagealphablending($tile, false);
        imagefilledrectangle($tile, 0, 0, $w - 1, $h - 1, self::color($tile, $stroke));
        self::mask($tile, $shape, $radius, false);

        $iw = $w - 2 * $strokeWidth;
        $ih = $h - 2 * $strokeWidth;
        $ir = max(0, $radius - $strokeWidth);

        if ($iw > 0 && $ih > 0) {
            self::mask($tile, $shape, $ir, true, $strokeWidth, $strokeWidth, $iw, $ih);

            if ($hasFill) {
                imagealphablending($tile, true);
                imagecopy($tile, $this->fillTile($iw, $ih, $shape, $ir, $fill, $fill2, $layer['gradient'] ?? 'none'), $strokeWidth, $strokeWidth, 0, 0, $iw, $ih);
            }
        }

        return [$tile, 0];
    }

    private function fillTile(int $w, int $h, string $shape, int $radius, string $fill, string $fill2, string $gradient): GdImage
    {
        if ($fill2 !== '' && in_array($gradient, ['vertical', 'horizontal', 'diagonal'], true)) {
            $tile = $this->gradient($w, $h, $fill, $fill2, $gradient);
        } else {
            $tile = self::newTile($w, $h);
            imagealphablending($tile, false);
            imagefilledrectangle($tile, 0, 0, $w - 1, $h - 1, self::color($tile, $fill));
        }

        self::mask($tile, $shape, $radius, false);

        return $tile;
    }

    private function gradient(int $w, int $h, string $from, string $to, string $direction): GdImage
    {
        $tile = self::newTile($w, $h);
        imagealphablending($tile, false);
        $a = self::rgba($from);
        $b = self::rgba($to);
        $mix = fn (float $t) => imagecolorallocatealpha($tile,
            (int) round($a[0] + ($b[0] - $a[0]) * $t),
            (int) round($a[1] + ($b[1] - $a[1]) * $t),
            (int) round($a[2] + ($b[2] - $a[2]) * $t),
            (int) round($a[3] + ($b[3] - $a[3]) * $t));

        if ($direction === 'horizontal') {
            for ($x = 0; $x < $w; $x++) {
                imagefilledrectangle($tile, $x, 0, $x, $h - 1, $mix($w > 1 ? $x / ($w - 1) : 0));
            }
        } elseif ($direction === 'diagonal') {
            $max = max(1, $w + $h - 2);
            for ($k = 0; $k <= $max; $k++) {
                imageline($tile, max(0, $k - $h + 1), min($h - 1, $k), min($w - 1, $k), max(0, $k - $w + 1), $mix($k / $max));
            }
        } else {
            for ($y = 0; $y < $h; $y++) {
                imagefilledrectangle($tile, 0, $y, $w - 1, $y, $mix($h > 1 ? $y / ($h - 1) : 0));
            }
        }

        return $tile;
    }

    /* ---------------------------------------------------------------------
     | Images, user photos, video frames
     * ------------------------------------------------------------------- */

    /** @return array{0: GdImage, 1: int}|null */
    private function imageTile(array $layer, GdImage|false|null $src): ?array
    {
        if (! $src) {
            return null;
        }

        $w = self::clamp((int) ($layer['w'] ?? 100), 1, self::MAX_OUTPUT);
        $h = self::clamp((int) ($layer['h'] ?? 100), 1, self::MAX_OUTPUT);
        $sw = imagesx($src);
        $sh = imagesy($src);
        $tile = self::newTile($w, $h);
        imagealphablending($tile, false);

        switch ($layer['fit'] ?? 'cover') {
            case 'stretch':
                imagecopyresampled($tile, $src, 0, 0, 0, 0, $w, $h, $sw, $sh);
                break;
            case 'contain':
                $scale = min($w / $sw, $h / $sh);
                $dw = max(1, (int) round($sw * $scale));
                $dh = max(1, (int) round($sh * $scale));
                imagecopyresampled($tile, $src, intdiv($w - $dw, 2), intdiv($h - $dh, 2), 0, 0, $dw, $dh, $sw, $sh);
                break;
            default: // cover, cropped around the focus point
                $scale = max($w / $sw, $h / $sh);
                $cw = $w / $scale;
                $ch = $h / $scale;
                $fx = self::clamp((int) ($layer['focusX'] ?? 50), 0, 100) / 100;
                $fy = self::clamp((int) ($layer['focusY'] ?? 50), 0, 100) / 100;
                imagecopyresampled($tile, $src, 0, 0, (int) round(($sw - $cw) * $fx), (int) round(($sh - $ch) * $fy), $w, $h, (int) round($cw), (int) round($ch));
        }

        if (! empty($layer['flipX'])) {
            imageflip($tile, IMG_FLIP_HORIZONTAL);
        }
        if (! empty($layer['flipY'])) {
            imageflip($tile, IMG_FLIP_VERTICAL);
        }

        if (! empty($layer['grayscale'])) {
            imagefilter($tile, IMG_FILTER_GRAYSCALE);
        }
        if ($brightness = self::clamp((int) ($layer['brightness'] ?? 0), -100, 100)) {
            imagefilter($tile, IMG_FILTER_BRIGHTNESS, (int) round($brightness * 2.55));
        }
        if ($contrast = self::clamp((int) ($layer['contrast'] ?? 0), -100, 100)) {
            imagefilter($tile, IMG_FILTER_CONTRAST, -$contrast);
        }
        for ($i = self::clamp((int) ($layer['blur'] ?? 0), 0, 60); $i > 0; $i--) {
            imagefilter($tile, IMG_FILTER_GAUSSIAN_BLUR);
        }

        if (! empty($layer['tint']) && $w * $h <= 1_500_000) {
            self::tint($tile, $layer['tint']);
        }

        if (($layer['mask'] ?? 'none') === 'circle') {
            self::mask($tile, 'ellipse', 0, false);
        } elseif (($radius = (int) ($layer['radius'] ?? 0)) > 0) {
            self::mask($tile, 'rect', $radius, false);
        }

        return [$tile, 0];
    }

    /** @return array{0: GdImage, 1: int}|null */
    private function photoTile(array $layer, ?string $path, bool $placeholder): ?array
    {
        if ($path !== null && is_file($path)) {
            return $this->imageTile($layer, @imagecreatefromstring((string) file_get_contents($path)));
        }

        if (! $placeholder) {
            return null;
        }

        $w = self::clamp((int) ($layer['w'] ?? 100), 1, self::MAX_OUTPUT);
        $h = self::clamp((int) ($layer['h'] ?? 100), 1, self::MAX_OUTPUT);
        $tile = self::newTile($w, $h);
        imagealphablending($tile, false);
        imagefilledrectangle($tile, 0, 0, $w - 1, $h - 1, self::color($tile, '#dcdce8'));
        imagealphablending($tile, true);
        $grey = self::color($tile, '#a9a9bd');
        $unit = min($w, $h);
        imagefilledellipse($tile, intdiv($w, 2), (int) ($h * 0.40), (int) ($unit * 0.34), (int) ($unit * 0.34), $grey);
        imagefilledellipse($tile, intdiv($w, 2), (int) ($h * 0.40 + $unit * 0.45), (int) ($unit * 0.62), (int) ($unit * 0.5), $grey);

        if (($layer['mask'] ?? 'none') === 'circle') {
            self::mask($tile, 'ellipse', 0, false);
        } elseif (($radius = (int) ($layer['radius'] ?? 0)) > 0) {
            self::mask($tile, 'rect', $radius, false);
        }

        return [$tile, 0];
    }

    /** Built-in UI kit pieces ("kit:battery") or uploaded image assets (id). */
    private function assetImage(mixed $key): GdImage|false|null
    {
        if ($key === null || $key === '') {
            return null;
        }

        $key = (string) $key;

        if (! array_key_exists($key, $this->images)) {
            $path = null;

            if (str_starts_with($key, 'kit:')) {
                $name = preg_replace('/[^a-z0-9-]/', '', substr($key, 4));
                $path = resource_path("ui-kit/{$name}.png");
            } elseif (ctype_digit($key)) {
                $asset = Asset::where('kind', 'image')->find((int) $key);
                $path = $asset?->absolutePath();
            }

            $this->images[$key] = $path && is_file($path) ? @imagecreatefromstring((string) file_get_contents($path)) : false;
        }

        return $this->images[$key];
    }

    /* ---------------------------------------------------------------------
     | Watermark (free plan)
     * ------------------------------------------------------------------- */

    /**
     * Diagonal text repeated over the whole picture, so it cannot be cropped or painted out.
     * The tag (e.g. the user's ID) shows who a copied picture came from.
     */
    private function watermark(GdImage $canvas, string $tag = '', bool $light = false): void
    {
        $w = imagesx($canvas);
        $h = imagesy($canvas);
        $font = Fonts::path('sans-bold');
        $size = max(14, min($w, $h) / 22);
        $pt = $size * self::PT_PER_PX;
        $text = 'DEEP SHOT  ·  PREVIEW'.($tag !== '' ? '  ·  '.mb_substr($tag, 0, 24) : '');
        $white = imagecolorallocatealpha($canvas, 255, 255, 255, $light ? 92 : 80);
        $dark = imagecolorallocatealpha($canvas, 0, 0, 0, $light ? 112 : 105);
        $stepX = (int) ($size * ($tag !== '' ? 19 : 14));
        $stepY = (int) ($size * 6);

        imagealphablending($canvas, true);
        for ($y = -$h; $y < 2 * $h; $y += $stepY) {
            for ($x = -$w; $x < 2 * $w; $x += $stepX) {
                $ox = $x + (intdiv($y, $stepY) % 2) * intdiv($stepX, 2);
                imagettftext($canvas, $pt, 25, $ox + 1, $y + 1, $dark, $font, $text);
                imagettftext($canvas, $pt, 25, $ox, $y, $white, $font, $text);
            }
        }
    }

    /* ---------------------------------------------------------------------
     | Pixel helpers
     * ------------------------------------------------------------------- */

    private static function newTile(int $w, int $h): GdImage
    {
        $tile = imagecreatetruecolor(max(1, $w), max(1, $h));
        imagealphablending($tile, false);
        imagesavealpha($tile, true);
        imagefilledrectangle($tile, 0, 0, max(1, $w) - 1, max(1, $h) - 1, imagecolorallocatealpha($tile, 0, 0, 0, 127));
        imagealphablending($tile, true);

        return $tile;
    }

    /**
     * Smooth-edged mask. Keeps only the shape (rounded rect or ellipse) filling the image,
     * or with $invert clears the shape at x, y, w, h (used to cut the hole inside a border).
     * Only edge pixels are computed one by one; everything else is filled in bulk, so it is fast.
     */
    private static function mask(GdImage $im, string $shape, int $radius, bool $invert, int $x0 = 0, int $y0 = 0, ?int $w = null, ?int $h = null): void
    {
        $W = imagesx($im);
        $H = imagesy($im);
        $w ??= $W;
        $h ??= $H;
        imagealphablending($im, false);
        $clear = imagecolorallocatealpha($im, 0, 0, 0, 127);

        if ($shape === 'ellipse') {
            self::maskEllipse($im, $x0, $y0, $w, $h, $invert, $clear);

            return;
        }

        $r = min($radius, intdiv($w, 2), intdiv($h, 2));
        $x1 = $x0 + $w;
        $y1 = $y0 + $h;

        if ($invert) {
            if ($w - 2 * $r > 0) {
                imagefilledrectangle($im, $x0 + $r, $y0, $x1 - $r - 1, $y1 - 1, $clear);
            }
            if ($h - 2 * $r > 0) {
                imagefilledrectangle($im, $x0, $y0 + $r, $x1 - 1, $y1 - $r - 1, $clear);
            }
        }

        if ($r <= 0) {
            return;
        }

        $corners = [
            [$x0, $y0, $x0 + $r, $y0 + $r],
            [$x1 - $r, $y0, $x1 - $r, $y0 + $r],
            [$x0, $y1 - $r, $x0 + $r, $y1 - $r],
            [$x1 - $r, $y1 - $r, $x1 - $r, $y1 - $r],
        ];

        foreach ($corners as [$sx, $sy, $cx, $cy]) {
            for ($py = $sy; $py < $sy + $r; $py++) {
                for ($px = $sx; $px < $sx + $r; $px++) {
                    $coverage = max(0.0, min(1.0, $r - sqrt(($px + 0.5 - $cx) ** 2 + ($py + 0.5 - $cy) ** 2) + 0.5));
                    self::fade($im, $px, $py, $invert ? 1 - $coverage : $coverage);
                }
            }
        }
    }

    private static function maskEllipse(GdImage $im, int $x0, int $y0, int $w, int $h, bool $invert, int $clear): void
    {
        $W = imagesx($im);
        $rx = $w / 2;
        $ry = $h / 2;
        $cx = $x0 + $rx;
        $cy = $y0 + $ry;

        for ($y = $y0; $y < $y0 + $h; $y++) {
            $dy = abs($y + 0.5 - $cy);
            $outer = $dy < $ry + 1 ? ($rx + 1) * sqrt(1 - ($dy / ($ry + 1)) ** 2) : -1;
            $inner = $ry > 1 && $dy < $ry - 1 ? max(0, $rx - 1) * sqrt(1 - ($dy / ($ry - 1)) ** 2) : 0;

            if ($outer < 0) {
                if (! $invert) {
                    imagefilledrectangle($im, 0, $y, $W - 1, $y, $clear);
                }

                continue;
            }

            // Edge bands left and right; between them is fully inside, beyond them fully outside
            $bands = $inner > 1
                ? [[(int) floor($cx - $outer - 1), (int) ceil($cx - $inner + 1)], [(int) floor($cx + $inner - 1), (int) ceil($cx + $outer + 1)]]
                : [[(int) floor($cx - $outer - 1), (int) ceil($cx + $outer + 1)]];

            $first = max($x0, $bands[0][0]);
            $last = min($x0 + $w - 1, end($bands)[1]);

            if (! $invert) {
                if ($first > 0) {
                    imagefilledrectangle($im, 0, $y, $first - 1, $y, $clear);
                }
                if ($last < $W - 1) {
                    imagefilledrectangle($im, $last + 1, $y, $W - 1, $y, $clear);
                }
            } elseif (count($bands) === 2 && $bands[0][1] + 1 <= $bands[1][0] - 1) {
                imagefilledrectangle($im, $bands[0][1] + 1, $y, $bands[1][0] - 1, $y, $clear);
            }

            foreach ($bands as [$from, $to]) {
                for ($x = max($x0, $from); $x <= min($x0 + $w - 1, $to); $x++) {
                    $ex = $x + 0.5 - $cx;
                    $ey = $y + 0.5 - $cy;
                    $f = ($ex / $rx) ** 2 + ($ey / $ry) ** 2 - 1;
                    $grad = 2 * sqrt($ex * $ex / $rx ** 4 + $ey * $ey / $ry ** 4);
                    $coverage = $grad > 0 ? max(0.0, min(1.0, 0.5 - $f / $grad)) : 1.0;
                    self::fade($im, $x, $y, $invert ? 1 - $coverage : $coverage);
                }
            }
        }
    }

    private static function fade(GdImage $im, int $x, int $y, float $coverage): void
    {
        if ($coverage >= 1) {
            return;
        }

        $c = imagecolorat($im, $x, $y);
        $alpha = ($c >> 24) & 0x7F;
        $newAlpha = (int) round(127 - (127 - $alpha) * $coverage);
        imagesetpixel($im, $x, $y, ($c & 0xFFFFFF) | ($newAlpha << 24));
    }

    /** Recolour every pixel to one colour, keeping its transparency (for icons). */
    private static function tint(GdImage $im, string $hex): void
    {
        [$r, $g, $b] = self::rgba($hex);
        $rgb = ($r << 16) | ($g << 8) | $b;
        $w = imagesx($im);
        $h = imagesy($im);

        imagealphablending($im, false);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $alpha = (imagecolorat($im, $x, $y) >> 24) & 0x7F;
                if ($alpha < 127) {
                    imagesetpixel($im, $x, $y, $rgb | ($alpha << 24));
                }
            }
        }
    }

    /** "#rgb", "#rrggbb", "#rrggbbaa" or "transparent" → [r, g, b, gdAlpha 0..127] */
    public static function rgba(?string $hex): array
    {
        $hex = strtolower(trim((string) $hex));

        if ($hex === '' || $hex === 'transparent') {
            return [0, 0, 0, 127];
        }

        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        if (! preg_match('/^[0-9a-f]{6}([0-9a-f]{2})?$/', $hex)) {
            return [0, 0, 0, 0];
        }

        $a = strlen($hex) === 8 ? hexdec(substr($hex, 6, 2)) : 255;

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)), (int) round(127 - $a / 255 * 127)];
    }

    private static function color(GdImage $im, ?string $hex): int
    {
        [$r, $g, $b, $a] = self::rgba($hex);

        return imagecolorallocatealpha($im, $r, $g, $b, $a);
    }

    private static function alphaOf(?string $hex): int
    {
        return self::rgba($hex)[3];
    }

    /** Same colour with its opacity multiplied by $factor, as #rrggbbaa. */
    private static function withAlpha(string $hex, float $factor): string
    {
        [$r, $g, $b, $a] = self::rgba($hex);
        $opacity = (127 - $a) / 127 * $factor;

        return sprintf('#%02x%02x%02x%02x', $r, $g, $b, (int) round($opacity * 255));
    }

    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    private static function clampF(float $value, float $min, float $max): float
    {
        return max($min, min($max, $value));
    }
}
