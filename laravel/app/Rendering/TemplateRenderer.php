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
        $keys = ['x', 'y', 'w', 'h', 'size', 'letterSpacing', 'strokeWidth', 'shadowX', 'shadowY', 'shadowBlur', 'bgPadding', 'bgRadius', 'radius', 'blur'];
        $design['width'] = (int) ($design['width'] ?? 1080) * $f;
        $design['height'] = (int) ($design['height'] ?? 1080) * $f;

        foreach ($design['layers'] ?? [] as $i => $layer) {
            foreach ($keys as $key) {
                if (isset($layer[$key]) && is_numeric($layer[$key])) {
                    $design['layers'][$i][$key] = is_float($layer[$key]) ? $layer[$key] * $f : (int) $layer[$key] * $f;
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
        $pad = (int) ceil($size + $strokeWidth + $blur + max(abs($sx), abs($sy)) + $bgPad);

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

        // Background pill that follows the text size (labels, badges, highlights)
        if (! empty($layer['bgColor']) && self::alphaOf($layer['bgColor']) < 127) {
            $left = min(array_map(fn ($p) => $p[1], $placed));
            $right = max(array_map(fn ($p) => $p[1] + $p[3], $placed));
            $bw = (int) round($right - $left + 2 * $bgPad);
            $bh = (int) round($blockH + 2 * $bgPad);
            $pill = $this->fillTile(max(1, $bw), max(1, $bh), 'rect', (int) ($layer['bgRadius'] ?? 0), $layer['bgColor'], '', 'none');
            imagecopy($tile, $pill, (int) round($left - $bgPad), (int) round($pad + $top - $bgPad), 0, 0, $bw, $bh);
        }

        // Soft shadow: the text drawn in a small disk of offsets with low alpha
        if (! empty($layer['shadowColor']) && ($sx || $sy || $blur)) {
            $offsets = [[0, 0]];
            for ($r = 1; $r <= $blur; $r++) {
                for ($a = 0; $a < 8; $a++) {
                    $offsets[] = [(int) round(cos($a * M_PI / 4) * $r), (int) round(sin($a * M_PI / 4) * $r)];
                }
            }
            $shadow = self::withAlpha($layer['shadowColor'], count($offsets) > 1 ? 1 / sqrt(count($offsets)) : 1);
            $color = self::color($tile, $shadow);
            foreach ($offsets as [$ox, $oy]) {
                $this->drawLines($tile, $placed, $font, $pt, $spacing, $color, $sx + $ox, $sy + $oy);
            }
        }

        // Outline
        if ($strokeWidth > 0 && ! empty($layer['strokeColor'])) {
            $color = self::color($tile, $layer['strokeColor']);
            $steps = max(16, $strokeWidth * 8);
            for ($i = 0; $i < $steps; $i++) {
                $angle = 2 * M_PI * $i / $steps;
                $this->drawLines($tile, $placed, $font, $pt, $spacing, $color, (int) round(cos($angle) * $strokeWidth), (int) round(sin($angle) * $strokeWidth));
            }
        }

        $this->drawLines($tile, $placed, $font, $pt, $spacing, self::color($tile, $layer['color'] ?? '#111111'), 0, 0);

        return [$tile, $pad];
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
