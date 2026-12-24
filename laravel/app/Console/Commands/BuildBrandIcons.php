<?php

namespace App\Console\Commands;

use App\Support\Settings;
use GdImage;
use Illuminate\Console\Command;

/**
 * Makes the Deep Shot logo mark (blue "D" + grey "S" triangles in a ring) from the\n * official logo image, then writes the app icons and logos.
 *
 *   php artisan deepshot:brand-icons
 *
 * Source: resources/brand/logo-source.png (the official logo). Replace it and run again.
 */
class BuildBrandIcons extends Command
{
    protected $signature = 'deepshot:brand-icons';

    protected $description = 'Create the app icons, favicon and logo files from the Deep Shot mark';

    public const BLUE = '#1A7FD8';

    public const GREY = '#4E5A63';

    public const RING = '#5B6670';

    /** Where the mark sits in resources/brand/logo-source.png: x, y, size (the text below it is left out). */
    private const SOURCE_CROP = [106, 62, 214];

    /** Background colour of the source image. */
    private const SOURCE_BG = [238, 238, 239];

    public bool $dark = false;

    public function handle(): int
    {
        $public = base_path('../public');
        @mkdir("{$public}/brand", 0755, true);

        // App icons: white tile, mark centred
        $this->save($this->tile(512, 0.74, 0.2), "{$public}/icons/icon-512.png");
        $this->save($this->tile(192, 0.74, 0.2), "{$public}/icons/icon-192.png");
        $this->save($this->tile(512, 0.6, 0), "{$public}/icons/maskable-512.png");
        $this->save($this->tile(180, 0.72, 0), "{$public}/icons/apple-touch-icon.png");
        $this->save($this->mark(32), "{$public}/icons/favicon-32.png");
        file_put_contents("{$public}/favicon.ico", $this->ico([16, 32, 48]));

        // Logos (transparent): mark only (light + dark mode), horizontal and vertical with the name as text
        $this->save($this->mark(512), "{$public}/brand/mark-512.png");
        $this->save($this->mark(160), "{$public}/brand/mark.png");
        $this->dark = true;
        $this->save($this->mark(160), "{$public}/brand/mark-dark.png");
        $this->dark = false;
        $name = Settings::get('brand.name') ?: 'Deep Shot';
        $this->save($this->horizontal($name, 160), "{$public}/brand/logo-horizontal.png");
        $this->save($this->vertical($name, 360), "{$public}/brand/logo-vertical.png");

        $this->info('Brand icons written to public/icons and public/brand.');

        return self::SUCCESS;
    }

    /**
     * The mark on a transparent square, taken from the original logo image so the
     * D and S keep their exact shape: enlarged, background removed, edges sharpened
     * and each part repainted in its flat brand colour.
     */
    public function mark(int $size): GdImage
    {
        static $cache = [];
        $key = $size.($this->dark ? 'd' : '');
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        $src = imagecreatefrompng(resource_path('brand/logo-source.png'));
        [$cx, $cy, $cs] = self::SOURCE_CROP;
        $crop = imagecrop($src, ['x' => $cx, 'y' => $cy, 'width' => $cs, 'height' => $cs]);
        $big = max(1024, $size * 2);
        $up = imagescale($crop, $big, $big, IMG_BICUBIC);

        $blue = self::rgb($this->dark ? '#3A9BF0' : self::BLUE);
        $grey = self::rgb($this->dark ? '#C9D1D8' : self::GREY);
        [$br, $bg, $bb] = self::SOURCE_BG;
        $im = $this->blank($big, $big);

        for ($y = 0; $y < $big; $y++) {
            for ($x = 0; $x < $big; $x++) {
                $c = imagecolorat($up, $x, $y);
                $r = ($c >> 16) & 255;
                $g = ($c >> 8) & 255;
                $b = $c & 255;
                $d = max(abs($r - $br), abs($g - $bg), abs($b - $bb));
                if ($d < 12) {
                    continue;
                }
                $isBlue = ($b - $r) > 45;
                $cover = min(1, $d / ($isBlue ? 190 : 150));
                $alpha = max(0, min(1, ($cover - 0.5) * 2.4 + 0.5)); // sharpen the soft edges
                if ($alpha <= 0) {
                    continue;
                }
                [$pr, $pg, $pb] = $isBlue ? $blue : $grey;
                imagesetpixel($im, $x, $y, imagecolorallocatealpha($im, $pr, $pg, $pb, (int) round(127 * (1 - $alpha))));
            }
        }

        $out = $this->blank($size, $size);
        imagecopyresampled($out, $im, 0, 0, 0, 0, $size, $size, $big, $big);

        return $cache[$key] = $out;
    }

    private static function rgb(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    /** App icon: white tile (rounded when $radius > 0) with the mark at $scale of its size. */
    private function tile(int $size, float $scale, float $radius): GdImage
    {
        $k = 4;
        $big = $size * $k;
        $bg = $this->blank($big, $big);
        $white = imagecolorallocate($bg, 255, 255, 255);
        $r = (int) round($big * $radius);
        if ($r > 0) {
            imagefilledrectangle($bg, $r, 0, $big - $r - 1, $big - 1, $white);
            imagefilledrectangle($bg, 0, $r, $big - 1, $big - $r - 1, $white);
            foreach ([[$r, $r], [$big - $r - 1, $r], [$r, $big - $r - 1], [$big - $r - 1, $big - $r - 1]] as [$x, $y]) {
                imagefilledellipse($bg, $x, $y, $r * 2, $r * 2, $white);
            }
        } else {
            imagefilledrectangle($bg, 0, 0, $big - 1, $big - 1, $white);
        }
        $out = $this->blank($size, $size);
        imagecopyresampled($out, $bg, 0, 0, 0, 0, $size, $size, $big, $big);

        $m = (int) round($size * $scale);
        $mark = $this->mark($m);
        imagealphablending($out, true);
        imagecopy($out, $mark, (int) (($size - $m) / 2), (int) (($size - $m) / 2), 0, 0, $m, $m);
        imagealphablending($out, false);

        return $out;
    }

    /** Mark + name on one line. First word blue, the rest grey (like the original logo). */
    private function horizontal(string $name, int $height): GdImage
    {
        $font = resource_path('fonts/serif-bold.ttf');
        $pt = $height * 0.34 * 0.75;
        [$first, $rest] = $this->split($name);
        $w1 = $this->textWidth($first, $font, $pt);
        $w2 = $rest === '' ? 0 : $this->textWidth(' '.$rest, $font, $pt);
        $gap = (int) ($height * 0.12);
        $width = $height + $gap + (int) ceil($w1 + $w2) + 8;

        $im = $this->blank($width, $height);
        imagealphablending($im, true);
        imagecopy($im, $this->mark($height), 0, 0, 0, 0, $height, $height);
        $baseline = (int) ($height / 2 + $pt / 0.75 * 0.36);
        imagettftext($im, $pt, 0, $height + $gap, $baseline, $this->color($im, self::BLUE), $font, $first);
        if ($rest !== '') {
            imagettftext($im, $pt, 0, (int) ($height + $gap + $w1), $baseline, $this->color($im, self::GREY), $font, ' '.$rest);
        }
        imagealphablending($im, false);

        return $im;
    }

    /** Mark above the name, centred. */
    private function vertical(string $name, int $width): GdImage
    {
        $font = resource_path('fonts/serif-bold.ttf');
        $markSize = (int) ($width * 0.62);
        $pt = $width * 0.13 * 0.75;
        [$first, $rest] = $this->split($name);
        $w1 = $this->textWidth($first, $font, $pt);
        $w2 = $rest === '' ? 0 : $this->textWidth(' '.$rest, $font, $pt);
        $height = $markSize + (int) ($width * 0.24);

        $im = $this->blank($width, $height);
        imagealphablending($im, true);
        imagecopy($im, $this->mark($markSize), (int) (($width - $markSize) / 2), 0, 0, 0, $markSize, $markSize);
        $x = ($width - $w1 - $w2) / 2;
        $baseline = (int) ($markSize + $width * 0.17);
        imagettftext($im, $pt, 0, (int) $x, $baseline, $this->color($im, self::BLUE), $font, $first);
        if ($rest !== '') {
            imagettftext($im, $pt, 0, (int) ($x + $w1), $baseline, $this->color($im, self::GREY), $font, ' '.$rest);
        }
        imagealphablending($im, false);

        return $im;
    }

    /** favicon.ico holding PNG images (supported by every current browser). */
    private function ico(array $sizes): string
    {
        $images = array_map(function (int $size) {
            ob_start();
            imagepng($this->mark($size));

            return [$size, ob_get_clean()];
        }, $sizes);

        $header = pack('vvv', 0, 1, count($images));
        $offset = 6 + 16 * count($images);
        $dir = '';
        $data = '';
        foreach ($images as [$size, $png]) {
            $dir .= pack('CCCCvvVV', $size % 256, $size % 256, 0, 0, 1, 32, strlen($png), $offset);
            $offset += strlen($png);
            $data .= $png;
        }

        return $header.$dir.$data;
    }

    private function split(string $name): array
    {
        $name = strtoupper(trim($name));
        $parts = preg_split('/\s+/', $name, 2);

        return [$parts[0], $parts[1] ?? ''];
    }

    private function textWidth(string $text, string $font, float $pt): float
    {
        $box = imagettfbbox($pt, 0, $font, $text);

        return $box[2] - $box[0];
    }

    private function blank(int $w, int $h): GdImage
    {
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocatealpha($im, 0, 0, 0, 127));

        return $im;
    }

    private function color(GdImage $im, string $hex): int
    {
        return imagecolorallocate($im, hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)));
    }

    private function save(GdImage $im, string $path): void
    {
        imagesavealpha($im, true);
        imagepng($im, $path, 9);
    }
}
