<?php

namespace App\Console\Commands;

use GdImage;
use Illuminate\Console\Command;

/**
 * Draws the built-in UI kit icons (generic app-design pieces) into resources/ui-kit/*.png.
 * Icons are black on transparent; the editor can tint them to any colour.
 * Shapes are defined on a 24×24 grid and drawn supersampled for smooth edges.
 */
class BuildUiKit extends Command
{
    protected $signature = 'deepshot:ui-kit';

    protected $description = 'Generate the built-in UI kit icons';

    private const OUT = 192;            // final size in px

    private const SS = 3;               // supersampling factor

    private const UNIT = self::OUT * self::SS / 24;

    public function handle(): int
    {
        $dir = resource_path('ui-kit');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        foreach (self::icons() as $name => $ops) {
            $big = imagecreatetruecolor(self::OUT * self::SS, self::OUT * self::SS);
            imagealphablending($big, false);
            imagesavealpha($big, true);
            imagefill($big, 0, 0, imagecolorallocatealpha($big, 0, 0, 0, 127));
            imagealphablending($big, true);
            $ink = imagecolorallocatealpha($big, 0, 0, 0, 0);

            foreach ($ops as $op) {
                $this->draw($big, $ink, $op);
            }

            $out = imagecreatetruecolor(self::OUT, self::OUT);
            imagealphablending($out, false);
            imagesavealpha($out, true);
            imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
            imagecopyresampled($out, $big, 0, 0, 0, 0, self::OUT, self::OUT, self::OUT * self::SS, self::OUT * self::SS);
            imagepng($out, "{$dir}/{$name}.png", 9);
        }

        $this->info(count(self::icons()).' icons written to resources/ui-kit');

        return self::SUCCESS;
    }

    private function draw(GdImage $im, int $ink, array $op): void
    {
        $u = self::UNIT;
        $type = array_shift($op);
        $width = 2.0;

        // ['erase', op] cuts the shape out (fully transparent) instead of painting it
        if ($type === 'erase') {
            imagealphablending($im, false);
            $this->draw($im, imagecolorallocatealpha($im, 0, 0, 0, 127), $op[0]);
            imagealphablending($im, true);

            return;
        }

        switch ($type) {
            case 'l':   // polyline [points], optional width
                [$pts] = $op;
                $width = $op[1] ?? 2.0;
                for ($i = 0; $i + 3 < count($pts); $i += 2) {
                    $this->segment($im, $ink, $pts[$i], $pts[$i + 1], $pts[$i + 2], $pts[$i + 3], $width);
                }
                break;
            case 'c':   // stroked circle
                [$cx, $cy, $r] = $op;
                $this->arc($im, $ink, $cx, $cy, $r, 0, 360, $op[3] ?? 2.0);
                break;
            case 'a':   // stroked arc, degrees clockwise from 3 o'clock
                [$cx, $cy, $r, $from, $to] = $op;
                $this->arc($im, $ink, $cx, $cy, $r, $from, $to, $op[5] ?? 2.0);
                break;
            case 'fc':  // filled circle
                [$cx, $cy, $r] = $op;
                imagefilledellipse($im, (int) round($cx * $u), (int) round($cy * $u), (int) round(2 * $r * $u), (int) round(2 * $r * $u), $ink);
                break;
            case 'fp':  // filled polygon
                [$pts] = $op;
                imagefilledpolygon($im, array_map(fn ($v) => (int) round($v * $u), $pts), $ink);
                break;
            case 'rr':  // stroked rounded rect
                [$x, $y, $w, $h, $r] = $op;
                $width = $op[5] ?? 2.0;
                $this->segment($im, $ink, $x + $r, $y, $x + $w - $r, $y, $width);
                $this->segment($im, $ink, $x + $r, $y + $h, $x + $w - $r, $y + $h, $width);
                $this->segment($im, $ink, $x, $y + $r, $x, $y + $h - $r, $width);
                $this->segment($im, $ink, $x + $w, $y + $r, $x + $w, $y + $h - $r, $width);
                if ($r > 0) {
                    $this->arc($im, $ink, $x + $r, $y + $r, $r, 180, 270, $width);
                    $this->arc($im, $ink, $x + $w - $r, $y + $r, $r, 270, 360, $width);
                    $this->arc($im, $ink, $x + $w - $r, $y + $h - $r, $r, 0, 90, $width);
                    $this->arc($im, $ink, $x + $r, $y + $h - $r, $r, 90, 180, $width);
                }
                break;
            case 'frr': // filled rounded rect
                [$x, $y, $w, $h, $r] = $op;
                $x1 = (int) round($x * $u);
                $y1 = (int) round($y * $u);
                $x2 = (int) round(($x + $w) * $u);
                $y2 = (int) round(($y + $h) * $u);
                $rr = (int) round($r * $u);
                imagefilledrectangle($im, $x1 + $rr, $y1, $x2 - $rr, $y2, $ink);
                imagefilledrectangle($im, $x1, $y1 + $rr, $x2, $y2 - $rr, $ink);
                if ($rr > 0) {
                    foreach ([[$x1 + $rr, $y1 + $rr], [$x2 - $rr, $y1 + $rr], [$x1 + $rr, $y2 - $rr], [$x2 - $rr, $y2 - $rr]] as [$cx, $cy]) {
                        imagefilledellipse($im, $cx, $cy, 2 * $rr, 2 * $rr, $ink);
                    }
                }
                break;
        }
    }

    /** Round-capped thick line made by stamping discs along it. */
    private function segment(GdImage $im, int $ink, float $x1, float $y1, float $x2, float $y2, float $width): void
    {
        $u = self::UNIT;
        $d = (int) round($width * $u);
        $len = hypot($x2 - $x1, $y2 - $y1) * $u;
        $steps = max(1, (int) ceil($len / 2));

        for ($i = 0; $i <= $steps; $i++) {
            $t = $i / $steps;
            imagefilledellipse($im, (int) round(($x1 + ($x2 - $x1) * $t) * $u), (int) round(($y1 + ($y2 - $y1) * $t) * $u), $d, $d, $ink);
        }
    }

    private function arc(GdImage $im, int $ink, float $cx, float $cy, float $r, float $from, float $to, float $width): void
    {
        $u = self::UNIT;
        $d = (int) round($width * $u);
        $len = deg2rad($to - $from) * $r * $u;
        $steps = max(2, (int) ceil(abs($len) / 2));

        for ($i = 0; $i <= $steps; $i++) {
            $a = deg2rad($from + ($to - $from) * $i / $steps);
            imagefilledellipse($im, (int) round(($cx + cos($a) * $r) * $u), (int) round(($cy + sin($a) * $r) * $u), $d, $d, $ink);
        }
    }

    /** @return array<string, list<array>> */
    public static function icons(): array
    {
        return [
            // Status bar
            'signal' => [['frr', 3, 15, 3, 5, 1], ['frr', 8, 12, 3, 8, 1], ['frr', 13, 8.5, 3, 11.5, 1], ['frr', 18, 5, 3, 15, 1]],
            'wifi' => [['a', 12, 19, 13, 225, 315], ['a', 12, 19, 8.5, 225, 315], ['a', 12, 19, 4, 225, 315], ['fc', 12, 19, 1.6]],
            'battery' => [['rr', 2, 7, 18, 10, 2.5, 1.6], ['frr', 4.4, 9.4, 13.2, 5.2, 1], ['frr', 21, 10, 1.8, 4, 0.8]],
            'battery-charging' => [['rr', 2, 7, 18, 10, 2.5, 1.6], ['fp', [12, 8.2, 7.5, 12.8, 10.8, 12.8, 9.5, 15.8, 14.5, 11.2, 11.2, 11.2]], ['frr', 21, 10, 1.8, 4, 0.8]],
            'bluetooth' => [['l', [7, 7, 17, 16.5, 12, 21, 12, 3, 17, 7.5, 7, 17]]],
            'airplane' => [['fp', [11, 2.5, 13, 2.5, 13.6, 9.5, 21.5, 14, 21.5, 16, 13.6, 13.5, 13.4, 18.3, 16, 20.3, 16, 21.8, 12, 20.8, 8, 21.8, 8, 20.3, 10.6, 18.3, 10.4, 13.5, 2.5, 16, 2.5, 14, 10.4, 9.5]]],
            'location-arrow' => [['fp', [20, 4, 4, 11, 11, 13, 13, 20]]],

            // Navigation
            'back' => [['l', [20, 12, 4.5, 12]], ['l', [11, 5.5, 4.5, 12, 11, 18.5]]],
            'chevron-left' => [['l', [15, 5, 8, 12, 15, 19]]],
            'chevron-right' => [['l', [9, 5, 16, 12, 9, 19]]],
            'chevron-down' => [['l', [5, 9, 12, 16, 19, 9]]],
            'chevron-up' => [['l', [5, 15, 12, 8, 19, 15]]],
            'close' => [['l', [6, 6, 18, 18]], ['l', [18, 6, 6, 18]]],
            'menu' => [['l', [4, 6.5, 20, 6.5]], ['l', [4, 12, 20, 12]], ['l', [4, 17.5, 20, 17.5]]],
            'more-vertical' => [['fc', 12, 5, 1.8], ['fc', 12, 12, 1.8], ['fc', 12, 19, 1.8]],
            'more-horizontal' => [['fc', 5, 12, 1.8], ['fc', 12, 12, 1.8], ['fc', 19, 12, 1.8]],
            'search' => [['c', 10.5, 10.5, 6.5], ['l', [15.5, 15.5, 20.5, 20.5]]],
            'home' => [['l', [3, 11, 12, 3.5, 21, 11]], ['l', [5.5, 9, 5.5, 20.5, 18.5, 20.5, 18.5, 9]], ['l', [10, 20.5, 10, 14.5, 14, 14.5, 14, 20.5]]],
            'grid' => [['rr', 3.5, 3.5, 7, 7, 1.8], ['rr', 13.5, 3.5, 7, 7, 1.8], ['rr', 3.5, 13.5, 7, 7, 1.8], ['rr', 13.5, 13.5, 7, 7, 1.8]],
            'list' => [['l', [9, 6, 20, 6]], ['l', [9, 12, 20, 12]], ['l', [9, 18, 20, 18]], ['fc', 4.5, 6, 1.4], ['fc', 4.5, 12, 1.4], ['fc', 4.5, 18, 1.4]],
            'filter' => [['l', [3.5, 5, 20.5, 5, 14, 12.5, 14, 19, 10, 21, 10, 12.5, 3.5, 5]]],
            'refresh' => [['a', 12, 12, 8, 200, 470], ['l', [20.5, 4.5, 20.3, 10, 15, 9.8]]],

            // People and communication
            'user' => [['c', 12, 8, 4], ['a', 12, 21, 8, 180, 360]],
            'users' => [['c', 9, 8.5, 3.5], ['a', 9, 20.5, 6.5, 180, 360], ['a', 16, 8.5, 3, 270, 450], ['a', 17, 20.5, 5, 270, 360]],
            'bell' => [['a', 12, 10.5, 6, 180, 360], ['l', [6, 10.5, 6, 15, 4, 17.5, 20, 17.5, 18, 15, 18, 10.5]], ['l', [10, 20.5, 14, 20.5]]],
            'mail' => [['rr', 3, 5.5, 18, 13, 2], ['l', [3.5, 7, 12, 13, 20.5, 7]]],
            'chat' => [['l', [4, 5, 20, 5, 20, 16, 9, 16, 4, 20, 4, 5]]],
            'send' => [['l', [21, 3, 10.5, 13.5]], ['l', [21, 3, 14.5, 21, 10.5, 13.5, 3, 9.5, 21, 3]]],
            'phone' => [['rr', 6.5, 2.5, 11, 19, 2.5], ['l', [10.5, 18, 13.5, 18]]],
            'call' => [['fp', [6.5, 3, 9.5, 3, 11, 7.5, 9, 9, 15, 15, 16.5, 13, 21, 14.5, 21, 17.5, 19, 20.5, 14, 19.5, 8.5, 15.5, 4.5, 10, 3.5, 5.5]]],
            'video' => [['rr', 2.5, 6, 13, 12, 2], ['fp', [16.5, 10, 21.5, 6.5, 21.5, 17.5, 16.5, 14]]],
            'mic' => [['rr', 9, 3, 6, 11, 3], ['a', 12, 11, 6.5, 0, 180], ['l', [12, 17.5, 12, 21]]],
            'camera' => [['l', [3, 8, 7.5, 8, 9.5, 5, 14.5, 5, 16.5, 8, 21, 8, 21, 19, 3, 19, 3, 8]], ['c', 12, 13, 3.5]],
            'image' => [['rr', 3, 3, 18, 18, 3], ['fc', 9, 9, 1.8], ['l', [20.5, 15, 15.5, 10, 4, 20.5]]],

            // Actions
            'plus' => [['l', [12, 4.5, 12, 19.5]], ['l', [4.5, 12, 19.5, 12]]],
            'minus' => [['l', [4.5, 12, 19.5, 12]]],
            'check' => [['l', [4.5, 12.5, 9.5, 17.5, 19.5, 6.5]]],
            'check-circle' => [['c', 12, 12, 9], ['l', [8, 12.5, 11, 15.5, 16.5, 9.5]]],
            'info' => [['c', 12, 12, 9], ['l', [12, 11, 12, 16.5]], ['fc', 12, 7.8, 1.3]],
            'alert' => [['l', [12, 3.5, 21, 19.5, 3, 19.5, 12, 3.5]], ['l', [12, 9.5, 12, 14]], ['fc', 12, 16.8, 1.2]],
            'edit' => [['l', [4, 20, 4.5, 15.5, 15.5, 4.5, 19.5, 8.5, 8.5, 19.5, 4, 20]], ['l', [13, 7, 17, 11]]],
            'trash' => [['l', [4, 6.5, 20, 6.5]], ['l', [9, 6.5, 9, 3.5, 15, 3.5, 15, 6.5]], ['l', [6, 6.5, 7, 20.5, 17, 20.5, 18, 6.5]]],
            'share' => [['l', [12, 3, 12, 15]], ['l', [7.5, 7.5, 12, 3, 16.5, 7.5]], ['l', [5, 12, 5, 20, 19, 20, 19, 12]]],
            'download' => [['l', [12, 3.5, 12, 15]], ['l', [7.5, 10.5, 12, 15, 16.5, 10.5]], ['l', [5, 20, 19, 20]]],
            'upload' => [['l', [12, 15, 12, 3.5]], ['l', [7.5, 8, 12, 3.5, 16.5, 8]], ['l', [5, 20, 19, 20]]],
            'copy' => [['rr', 8.5, 8.5, 12, 12, 2], ['l', [5.5, 15.5, 3.5, 15.5, 3.5, 3.5, 15.5, 3.5, 15.5, 5.5]]],
            'link' => [['rr', 2.5, 9, 10, 6, 3], ['rr', 11.5, 9, 10, 6, 3]],
            'settings' => array_merge(
                [['c', 12, 12, 3.2], ['c', 12, 12, 7]],
                array_map(fn ($a) => ['l', [12 + cos(deg2rad($a)) * 7.5, 12 + sin(deg2rad($a)) * 7.5, 12 + cos(deg2rad($a)) * 9.8, 12 + sin(deg2rad($a)) * 9.8], 2.6], range(0, 315, 45))
            ),
            'lock' => [['rr', 4.5, 10.5, 15, 10.5, 2], ['a', 12, 8, 4, 180, 360], ['l', [8, 8, 8, 10.5]], ['l', [16, 8, 16, 10.5]]],
            'unlock' => [['rr', 4.5, 10.5, 15, 10.5, 2], ['a', 12, 7, 4, 180, 330], ['l', [8, 7, 8, 10.5]]],
            'eye' => [['a', 12, 19.5, 11, 223, 317], ['a', 12, 4.5, 11, 43, 137], ['c', 12, 12, 3]],
            'eye-off' => [['a', 12, 19.5, 11, 223, 317], ['a', 12, 4.5, 11, 43, 137], ['c', 12, 12, 3], ['l', [4, 4, 20, 20]]],
            'key' => [['c', 7.5, 12, 4], ['l', [11.5, 12, 21, 12, 21, 15.5]], ['l', [17, 12, 17, 15]]],
            'fingerprint' => [['a', 12, 13, 8, 200, 340], ['a', 12, 13, 5, 180, 360], ['l', [7, 13, 7, 16]], ['l', [17, 13, 17, 19]], ['a', 12, 13, 2, 180, 360], ['l', [10, 13, 10, 20]], ['l', [14, 13, 14, 17]]],

            // Content
            'heart' => [['a', 8, 9, 4.3, 135, 315], ['a', 16, 9, 4.3, 225, 405], ['l', [4.95, 12.05, 12, 19.5, 19.05, 12.05]]],
            'heart-filled' => [['fc', 8, 9, 5.2], ['fc', 16, 9, 5.2], ['fp', [3.4, 11, 12, 20.5, 20.6, 11, 12, 7]]],
            'star' => [['l', self::star(12, 12.5, 9.5, 4.2)]],
            'star-filled' => [['fp', self::star(12, 12.5, 10, 4.4, false)]],
            'bookmark' => [['l', [6, 3.5, 18, 3.5, 18, 20.5, 12, 16, 6, 20.5, 6, 3.5]]],
            'calendar' => [['rr', 3.5, 5, 17, 15.5, 2], ['l', [3.5, 10, 20.5, 10]], ['l', [8, 3, 8, 7]], ['l', [16, 3, 16, 7]]],
            'clock' => [['c', 12, 12, 9], ['l', [12, 7, 12, 12, 15.5, 14]]],
            'location' => [['a', 12, 10, 7, 150, 390], ['l', [5.95, 13.5, 12, 21.5, 18.05, 13.5]], ['c', 12, 10, 2.5]],
            'cart' => [['l', [2.5, 3.5, 5.5, 3.5, 8, 15.5, 18.5, 15.5, 21, 7, 6.5, 7]], ['fc', 9, 19.5, 1.6], ['fc', 17.5, 19.5, 1.6]],
            'bag' => [['l', [4.5, 8, 19.5, 8, 18.5, 21, 5.5, 21, 4.5, 8]], ['a', 12, 8, 3.5, 180, 360]],
            'tag' => [['l', [3, 3, 11.5, 3, 21, 12.5, 12.5, 21, 3, 11.5, 3, 3]], ['fc', 7.5, 7.5, 1.4]],
            'gift' => [['rr', 3.5, 8, 17, 4.5, 1], ['l', [5, 12.5, 5, 20.5, 19, 20.5, 19, 12.5]], ['l', [12, 8, 12, 20.5]], ['a', 9.5, 6, 2.2, 90, 360], ['a', 14.5, 6, 2.2, 180, 450]],
            'play' => [['fp', [7, 4, 20, 12, 7, 20]]],
            'pause' => [['frr', 6, 4.5, 4, 15, 1], ['frr', 14, 4.5, 4, 15, 1]],
            'music' => [['l', [9, 18, 9, 5, 20, 3, 20, 16]], ['fc', 6.5, 18, 2.7], ['fc', 17.5, 16, 2.7]],
            'sun' => array_merge([['c', 12, 12, 4]], array_map(fn ($a) => ['l', [12 + cos(deg2rad($a)) * 7, 12 + sin(deg2rad($a)) * 7, 12 + cos(deg2rad($a)) * 9.5, 12 + sin(deg2rad($a)) * 9.5]], range(0, 315, 45))),
            'moon' => [['fc', 11, 13, 8.5], ['erase', ['fc', 16, 8.5, 7]]],
            'globe' => [['c', 12, 12, 9], ['l', [3, 12, 21, 12]], ['a', 3.5, 12, 11.4, -52, 52], ['a', 20.5, 12, 11.4, 128, 232]],
            'shield' => [['l', [12, 3, 20, 6, 20, 12]], ['l', [12, 3, 4, 6, 4, 12]], ['a', 12, 12, 8, 0, 180]],
            'thumbs-up' => [['rr', 3, 10.5, 4, 10, 1], ['l', [7, 11, 11, 3.5, 13.5, 4.5, 12.5, 9, 19, 9, 20.5, 11, 18.5, 19.5, 16.5, 20.5, 7, 20.5]]],
            'smile' => [['c', 12, 12, 9], ['a', 12, 12, 5, 25, 155], ['fc', 9, 9.5, 1.3], ['fc', 15, 9.5, 1.3]],
            'cloud' => [['a', 8, 14.5, 4.5, 90, 270], ['a', 12.5, 10.5, 5.5, 200, 340], ['a', 17, 15, 4, 270, 450], ['l', [8, 19, 17, 19]]],
            'wallet' => [['rr', 3, 6, 18, 13, 2.5], ['l', [21, 10.5, 15.5, 10.5, 15.5, 14.5, 21, 14.5]]],
            'card' => [['rr', 2.5, 5, 19, 14, 2.5], ['l', [2.5, 10, 21.5, 10]], ['l', [6, 15, 10, 15]]],
            'qr' => [['rr', 3.5, 3.5, 7, 7, 1], ['rr', 13.5, 3.5, 7, 7, 1], ['rr', 3.5, 13.5, 7, 7, 1], ['frr', 14, 14, 2.5, 2.5, 0.3], ['frr', 18, 18, 2.5, 2.5, 0.3], ['frr', 18, 14, 2.5, 2.5, 0.3], ['frr', 14, 18, 2.5, 2.5, 0.3]],

            // Form controls
            'radio-on' => [['c', 12, 12, 8.5], ['fc', 12, 12, 4.5]],
            'radio-off' => [['c', 12, 12, 8.5]],
            'checkbox-on' => [['frr', 3.5, 3.5, 17, 17, 3.5], ['erase', ['l', [7.5, 12.3, 10.6, 15.3, 16.5, 8.8], 2.2]]],
            'checkbox-off' => [['rr', 3.5, 3.5, 17, 17, 3.5]],
            'toggle-on' => [['frr', 1.5, 6.5, 21, 11, 5.5], ['erase', ['fc', 17, 12, 3.8]]],
            'toggle-off' => [['rr', 2.5, 7, 19, 10, 5, 1.6], ['fc', 7.5, 12, 3.3]],
        ];
    }

    /** Five-pointed star as a flat point list. */
    private static function star(float $cx, float $cy, float $outer, float $inner, bool $close = true): array
    {
        $pts = [];
        for ($i = 0; $i < 10; $i++) {
            $r = $i % 2 ? $inner : $outer;
            $a = deg2rad(-90 + $i * 36);
            $pts[] = $cx + cos($a) * $r;
            $pts[] = $cy + sin($a) * $r;
        }
        if ($close) {
            $pts[] = $pts[0];
            $pts[] = $pts[1];
        }

        return $pts;
    }
}
