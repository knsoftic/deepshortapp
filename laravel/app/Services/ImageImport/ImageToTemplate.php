<?php

namespace App\Services\ImageImport;

use App\Models\Template;
use App\Rendering\DesignSanitizer;
use App\Rendering\Fonts;
use App\Rendering\TemplateRenderer;
use App\Services\AssetFiles;
use GdImage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns a flat image (screenshot, card, poster…) into an editable template draft.
 *
 * Layers, bottom to top:
 *   1. the original image, locked, so the design always looks exactly like the upload;
 *   2. for every line of text found, a group of two layers:
 *      - a "cover" image that hides the old words (filled from the colours around them),
 *      - an editable text layer in the same place, size, colour, weight and alignment.
 *
 * A wrong detection is fixed by deleting its group; the original shows through again.
 * Without a TextReader the words are placeholders ("Text 1"…) for the admin to type over.
 */
class ImageToTemplate
{
    /** Longest side of the copy used to find text (speed); boxes are refined at full size. */
    private const ANALYSIS_SIDE = 1400;

    /** 1 original + 2 layers per text must stay under TemplateRenderer::MAX_LAYERS. */
    private const MAX_TEXTS = 70;

    private const PT_PER_PX = 0.75;

    private GdImage $img;

    private int $W;

    private int $H;

    public function __construct(private ?TextReader $reader = null) {}

    public function canReadWords(): bool
    {
        return (bool) $this->reader?->available();
    }

    /**
     * @param  string  $file  uploaded image (PNG, JPG, WEBP)
     * @param  array{w: int, h: int, items: list<array{text: string, x: float, y: float, w: float, h: float}>}|null  $offline  words read in the browser
     * @return array{template: Template, texts: int, read: ?string}  read: 'ai', 'offline' or null
     */
    public function import(string $file, string $name, ?int $categoryId, bool $readWords, ?array $offline = null): array
    {
        @ini_set('memory_limit', '768M');
        @set_time_limit(240);

        [$this->img, $resized] = $this->load($file);
        $this->W = imagesx($this->img);
        $this->H = imagesy($this->img);

        $png = tempnam(sys_get_temp_dir(), 'dsi');
        imagepng($this->img, $png, 6);

        try {
            $boxes = $this->detect();
            $read = $readWords && $this->canReadWords();
            $source = $read ? 'ai' : null;

            if (! $read && $offline !== null && $offline['items'] !== []) {
                // Words read in the browser (Tesseract): scale their boxes to this image
                $sx = $this->W / $offline['w'];
                $sy = $this->H / $offline['h'];
                $words = array_map(fn ($i) => [
                    'text' => $i['text'],
                    'x' => (int) round($i['x'] * $sx), 'y' => (int) round($i['y'] * $sy),
                    'w' => max(1, (int) round($i['w'] * $sx)), 'h' => max(1, (int) round($i['h'] * $sy)),
                    'align' => '', 'family' => '', 'bold' => null,
                ], $offline['items']);
                $items = $this->snapWords($words, $boxes);
                $read = true;
                $source = 'offline';
            } elseif ($read) {
                $result = $this->reader->read($png, $this->W, $this->H);
                if ($result['blocked']) {
                    throw ValidationException::withMessages(['image' => $result['reason'] ?: 'This image cannot be imported.']);
                }
                $items = $this->snapWords($result['items'], $boxes);
            } else {
                // Without words: skip lone shapes (icons, dots) and long thin bars (dividers)
                $items = array_values(array_filter($boxes, function ($b) {
                    $ratio = ($b['x1'] - $b['x0'] + 1) / max(1, $b['y1'] - $b['y0'] + 1);

                    return $b['parts'] >= 2 ? $ratio <= 60 : ($ratio >= 1.6 && $ratio <= 8);
                }));
            }

            $items = $this->limit($items);
            $original = AssetFiles::store($resized ? $png : $file, 'original.png', "{$name} · original");

            $layers = [[
                'id' => 'Loriginal',
                'type' => 'image',
                'name' => 'Original design',
                'asset' => (string) $original->id,
                'x' => 0, 'y' => 0, 'w' => $this->W, 'h' => $this->H,
                'fit' => 'stretch',
                'locked' => true,
            ]];

            // Measure every line first, then find fonts longest line first (more letters, surer match;
            // later lines then prefer the fonts already found, as designs use only a few)
            $lines = [];
            foreach ($items as $n => $item) {
                $lines[$n] = $this->measure($item['x0'], $item['y0'], $item['x1'], $item['y1'], ! $read);
            }
            $fonts = $this->findFonts($items, $lines, $read);

            $count = 0;
            foreach ($items as $n => $item) {
                $line = $lines[$n];
                if ($line === null) {
                    continue;
                }
                $line['font'] = $fonts[$n] ?? null;
                $count++;
                $group = 'G'.Str::random(8);
                $text = trim((string) ($item['text'] ?? ''));

                [$patch, $px, $py] = $this->cover($line);
                $patchFile = tempnam(sys_get_temp_dir(), 'dsp');
                imagepng($patch, $patchFile, 9);
                $asset = AssetFiles::store($patchFile, 'cover.png', "{$name} · cover {$count}");
                @unlink($patchFile);

                $layers[] = [
                    'type' => 'image',
                    'name' => "Cover {$count}",
                    'asset' => (string) $asset->id,
                    'x' => $px, 'y' => $py, 'w' => imagesx($patch), 'h' => imagesy($patch),
                    'fit' => 'stretch',
                    'group' => $group,
                ];
                $layers[] = $this->textLayer($line, $item, $text !== '' ? $text : "Text {$count}", $text !== '') + ['group' => $group];
            }

            $design = DesignSanitizer::clean([
                'width' => $this->W,
                'height' => $this->H,
                'background' => $this->hex($this->borderColor(0, 0, $this->W - 1, $this->H - 1)),
                'fields' => [],
                'layers' => $layers,
            ]);

            $name = Template::uniqueName($name);
            $template = Template::create([
                'name' => $name,
                'slug' => Template::uniqueSlug($name),
                'category_id' => $categoryId,
                'width' => $design['width'],
                'height' => $design['height'],
                'background' => $design['background'],
                'layers' => $design['layers'],
                'status' => 'draft',
            ]);

            return ['template' => $template, 'texts' => $count, 'read' => $source];
        } finally {
            @unlink($png);
        }
    }

    // ------------------------------------------------------------------ loading

    /** @return array{0: GdImage, 1: bool} the image (white behind transparency) and whether it was resized */
    private function load(string $file): array
    {
        $src = @imagecreatefromstring((string) file_get_contents($file));
        if (! $src) {
            throw ValidationException::withMessages(['image' => 'This image could not be read. Use PNG, JPG or WEBP.']);
        }
        if (! imageistruecolor($src)) {
            imagepalettetotruecolor($src);
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, TemplateRenderer::MAX_SIDE / max($w, $h));
        $nw = max(16, (int) round($w * $scale));
        $nh = max(16, (int) round($h * $scale));

        $out = imagecreatetruecolor($nw, $nh);
        imagefilledrectangle($out, 0, 0, $nw - 1, $nh - 1, imagecolorallocate($out, 255, 255, 255));
        imagealphablending($out, true);
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        return [$out, $nw !== $w || $nh !== $h];
    }

    // ------------------------------------------------------------------ finding text

    /**
     * Finds text lines: marks sharp colour edges, joins them into letter shapes, then joins
     * letters that sit side by side at the same height into lines.
     *
     * @return list<array{x0: int, y0: int, x1: int, y1: int, parts: int}> boxes at full size
     */
    private function detect(): array
    {
        $f = min(1, self::ANALYSIS_SIDE / max($this->W, $this->H));
        $a = $f < 1 ? imagescale($this->img, max(1, (int) round($this->W * $f)), max(1, (int) round($this->H * $f)), IMG_BILINEAR_FIXED) : $this->img;
        $aw = imagesx($a);
        $ah = imagesy($a);
        $f = $aw / $this->W;

        // 1. Edge mask (1 byte per pixel)
        $mask = str_repeat("\0", $aw * $ah);
        $row = function (int $y) use ($a, $aw): array {
            $r = [];
            for ($x = 0; $x < $aw; $x++) {
                $r[] = imagecolorat($a, $x, $y);
            }

            return $r;
        };
        $cur = $row(0);
        for ($y = 0; $y < $ah; $y++) {
            $next = $y + 1 < $ah ? $row($y + 1) : null;
            $base = $y * $aw;
            for ($x = 0; $x < $aw; $x++) {
                $c = $cur[$x];
                $r = ($c >> 16) & 255;
                $g = ($c >> 8) & 255;
                $b = $c & 255;
                $d = 0;
                if ($x + 1 < $aw) {
                    $o = $cur[$x + 1];
                    $d = max(abs($r - (($o >> 16) & 255)), abs($g - (($o >> 8) & 255)), abs($b - ($o & 255)));
                }
                if ($next !== null && $d <= 42) {
                    $o = $next[$x];
                    $d = max($d, abs($r - (($o >> 16) & 255)), abs($g - (($o >> 8) & 255)), abs($b - ($o & 255)));
                }
                if ($d > 42) {
                    $mask[$base + $x] = "\1";
                }
            }
            $cur = $next;
        }

        // 2. Runs per row (tiny gaps closed), joined with touching runs of the row above
        $parent = [];
        $runs = [];
        $prev = [];
        $find = function (int $i) use (&$parent): int {
            while ($parent[$i] !== $i) {
                $parent[$i] = $parent[$parent[$i]];
                $i = $parent[$i];
            }

            return $i;
        };
        for ($y = 0; $y < $ah; $y++) {
            $line = substr($mask, $y * $aw, $aw);
            $current = [];
            $x = strcspn($line, "\1");
            while ($x < $aw) {
                $ones = strspn($line, "\1", $x);
                $start = $x;
                $end = $x + $ones - 1;
                $count = $ones;
                $x = $end + 1;
                // close gaps of up to 2 px
                while ($x < $aw) {
                    $gap = strcspn($line, "\1", $x);
                    if ($gap > 2 || $x + $gap >= $aw) {
                        $x += $gap;
                        break;
                    }
                    $ones = strspn($line, "\1", $x + $gap);
                    $end = $x + $gap + $ones - 1;
                    $count += $ones;
                    $x = $end + 1;
                }
                $id = count($runs);
                $runs[] = [$y, $start, $end, $count];
                $parent[] = $id;
                foreach ($prev as [$pid, $ps, $pe]) {
                    if ($ps <= $end + 1 && $pe >= $start - 1) {
                        $ra = $find($id);
                        $rb = $find($pid);
                        if ($ra !== $rb) {
                            $parent[$ra] = $rb;
                        }
                    }
                }
                $current[] = [$id, $start, $end];
                if ($x < $aw) {
                    $x += strcspn($line, "\1", $x);
                }
            }
            $prev = $current;
        }

        // 3. Letter shapes
        $shapes = [];
        foreach ($runs as $id => [$y, $s, $e, $n]) {
            $root = $find($id);
            if (! isset($shapes[$root])) {
                $shapes[$root] = [$s, $y, $e, $y, 0];
            }
            $sh = &$shapes[$root];
            $sh[0] = min($sh[0], $s);
            $sh[2] = max($sh[2], $e);
            $sh[3] = $y;
            $sh[4] += $n;
            unset($sh);
        }
        // How much of each shape lies along its own outer border: outlines of input boxes,
        // buttons and cards are (almost) all border; letters have strokes inside.
        $len = $band = [];
        foreach ($runs as $id => [$y, $s, $e]) {
            $root = $find($id);
            [$x0, $y0, $x1, $y1] = $shapes[$root];
            $t = max(3, (int) round(0.18 * ($y1 - $y0 + 1)));
            $runLen = $e - $s + 1;
            $len[$root] = ($len[$root] ?? 0) + $runLen;
            $in = ($y - $y0 < $t || $y1 - $y < $t)
                ? $runLen
                : min($runLen, max(0, min($e, $x0 + $t - 1) - $s + 1) + max(0, $e - max($s, $x1 - $t + 1) + 1));
            $band[$root] = ($band[$root] ?? 0) + $in;
        }

        $boxes = [];
        foreach ($shapes as $root => [$x0, $y0, $x1, $y1, $n]) {
            $w = $x1 - $x0 + 1;
            $h = $y1 - $y0 + 1;
            if ($h < 3 || $h > 0.25 * $ah || $w > 0.9 * $aw || $n / ($w * $h) < 0.06) {
                continue;
            }
            $outline = $h >= 8 && $band[$root] / max(1, $len[$root]) >= 0.9 && ($w >= 1.4 * $h || $h >= 0.12 * $ah);
            if (! $outline) {
                $boxes[] = [$x0, $y0, $x1, $y1, 1];
            }
        }

        // 4. Letters → lines
        $changed = true;
        while ($changed) {
            $changed = false;
            usort($boxes, fn ($p, $q) => $p[1] <=> $q[1]);
            $n = count($boxes);
            for ($i = 0; $i < $n; $i++) {
                if ($boxes[$i] === null) {
                    continue;
                }
                for ($j = $i + 1; $j < $n; $j++) {
                    if ($boxes[$j] === null) {
                        continue;
                    }
                    if ($boxes[$j][1] > $boxes[$i][3]) {
                        break;
                    }
                    if ($this->sameLine($boxes[$i], $boxes[$j])) {
                        $boxes[$i] = [
                            min($boxes[$i][0], $boxes[$j][0]), min($boxes[$i][1], $boxes[$j][1]),
                            max($boxes[$i][2], $boxes[$j][2]), max($boxes[$i][3], $boxes[$j][3]),
                            $boxes[$i][4] + $boxes[$j][4],
                        ];
                        $boxes[$j] = null;
                        $changed = true;
                    }
                }
            }
            $boxes = array_values(array_filter($boxes));
        }

        $out = [];
        foreach ($boxes as [$x0, $y0, $x1, $y1, $parts]) {
            $h = $y1 - $y0 + 1;
            if ($h < 5 || $h > 0.2 * $ah || $x1 - $x0 + 1 < 4) {
                continue;
            }
            $out[] = [
                'x0' => (int) floor($x0 / $f), 'y0' => (int) floor($y0 / $f),
                'x1' => (int) min($this->W - 1, ceil(($x1 + 1) / $f)), 'y1' => (int) min($this->H - 1, ceil(($y1 + 1) / $f)),
                'parts' => $parts,
            ];
        }

        return $out;
    }

    /** Two boxes on one text line: same height band, close side by side, similar size. */
    private function sameLine(array $a, array $b): bool
    {
        $ha = $a[3] - $a[1] + 1;
        $hb = $b[3] - $b[1] + 1;
        $small = min($ha, $hb);
        $big = max($ha, $hb);
        $overlap = min($a[3], $b[3]) - max($a[1], $b[1]) + 1;
        $gap = max($a[0], $b[0]) - min($a[2], $b[2]) - 1;

        return $overlap >= 0.5 * $small
            && $gap <= 0.75 * $small + 2
            && ($big <= 2.6 * $small || $overlap >= 0.9 * $small);
    }

    /**
     * Places the words a TextReader read onto the boxes found in the image, so positions
     * come from the pixels (exact) and words from the reader.
     */
    private function snapWords(array $words, array $boxes): array
    {
        $items = [];
        foreach ($words as $word) {
            $wx0 = $word['x'];
            $wy0 = $word['y'];
            $wx1 = $word['x'] + $word['w'];
            $wy1 = $word['y'] + $word['h'];
            $hit = null;
            foreach ($boxes as $b) {
                $bh = $b['y1'] - $b['y0'] + 1;
                $vOverlap = min($wy1, $b['y1']) - max($wy0, $b['y0']);
                $hOverlap = min($wx1, $b['x1']) - max($wx0, $b['x0']);
                if ($vOverlap >= 0.4 * min($bh, $word['h']) && $hOverlap > 0) {
                    $hit = $hit === null ? $b : [
                        'x0' => min($hit['x0'], $b['x0']), 'y0' => min($hit['y0'], $b['y0']),
                        'x1' => max($hit['x1'], $b['x1']), 'y1' => max($hit['y1'], $b['y1']),
                    ];
                }
            }
            $box = $hit ?? ['x0' => $wx0, 'y0' => $wy0, 'x1' => $wx1, 'y1' => $wy1];
            $items[] = $box + ['parts' => 2, 'text' => $word['text'], 'align' => $word['align'], 'family' => $word['family'], 'bold' => $word['bold'],
                'font' => $word['font'] ?? '', 'free_font' => $word['free_font'] ?? '', 'weight' => $word['weight'] ?? null, 'italic' => $word['italic'] ?? null];
        }

        return $items;
    }

    private function limit(array $items): array
    {
        if (count($items) > self::MAX_TEXTS) {
            usort($items, fn ($p, $q) => ($q['x1'] - $q['x0']) * ($q['y1'] - $q['y0']) <=> ($p['x1'] - $p['x0']) * ($p['y1'] - $p['y0']));
            $items = array_slice($items, 0, self::MAX_TEXTS);
        }
        usort($items, fn ($p, $q) => [$p['y0'], $p['x0']] <=> [$q['y0'], $q['x0']]);

        return $items;
    }

    // ------------------------------------------------------------------ measuring one line

    /**
     * Exact ink box, baseline, colour and weight of one line, measured at full size.
     * $strict skips areas that look like photos (only used without a TextReader).
     */
    private function measure(int $x0, int $y0, int $x1, int $y1, bool $strict): ?array
    {
        // Small margin: enough for soft letter edges, not enough to reach nearby boxes or lines
        $pad = max(3, (int) round(($y1 - $y0) * 0.1));
        [$x0, $y0, $x1, $y1] = $this->clampBox($x0 - $pad, $y0 - $pad, $x1 + $pad, $y1 + $pad);
        [$x0, $y0, $x1, $y1] = $this->cleanBox($x0, $y0, $x1, $y1, (int) ceil(($y1 - $y0) * 0.6));
        [$br, $bg, $bb, $spread] = $this->borderColor($x0, $y0, $x1, $y1);
        [$bgAt, $rough] = $this->backdrop($this->img, $x0, $y0, $x1, $y1);
        $threshold = 40;

        $dist = [];
        $maxD = 0;
        $near = 0;
        for ($y = $y0; $y <= $y1; $y++) {
            for ($x = $x0; $x <= $x1; $x++) {
                $c = imagecolorat($this->img, $x, $y);
                [$mr, $mg, $mb] = $bgAt($x - $x0, $y - $y0);
                $d = max(abs((($c >> 16) & 255) - $mr), abs((($c >> 8) & 255) - $mg), abs(($c & 255) - $mb));
                $dist[$y][$x] = $d;
                $maxD = max($maxD, $d);
                if ($d < 30) {
                    $near++;
                }
            }
        }
        $area = ($x1 - $x0 + 1) * ($y1 - $y0 + 1);
        // Text sits on a smooth backdrop (flat or gradient); photos and textures are rough
        if ($maxD <= $threshold || ($strict && ($near / $area < 0.35 || $rough > 8))) {
            return null;
        }

        // Tight box, rows profile and ink colour from the strongest pixels
        $tx0 = PHP_INT_MAX;
        $ty0 = PHP_INT_MAX;
        $tx1 = $ty1 = -1;
        $rows = [];
        $sum = [0, 0, 0, 0];
        $ink = 0;
        foreach ($dist as $y => $cols) {
            foreach ($cols as $x => $d) {
                if ($d <= $threshold) {
                    continue;
                }
                $ink++;
                $tx0 = min($tx0, $x);
                $tx1 = max($tx1, $x);
                $ty0 = min($ty0, $y);
                $ty1 = max($ty1, $y);
                $rows[$y] = ($rows[$y] ?? 0) + 1;
                if ($d >= 0.7 * $maxD) {
                    $c = imagecolorat($this->img, $x, $y);
                    $sum[0] += ($c >> 16) & 255;
                    $sum[1] += ($c >> 8) & 255;
                    $sum[2] += $c & 255;
                    $sum[3]++;
                }
            }
        }
        if ($ink < 12 || $ty1 - $ty0 < 3 || ($strict && $ink / $area > 0.6)) {
            return null;
        }

        // Baseline: bottom of the dense band (descenders below it are sparse)
        $peak = max($rows);
        $baseline = $ty1;
        for ($y = $ty1; $y > $ty0; $y--) {
            if (($rows[$y] ?? 0) >= 0.5 * $peak) {
                $baseline = $y;
                break;
            }
        }
        $capH = max(3, $baseline - $ty0 + 1);

        // Weight: typical stroke width across the middle of the letters
        $strokes = [];
        $strong = 0.5 * $maxD;
        for ($y = $ty0 + (int) ($capH * 0.3); $y <= $ty0 + (int) ($capH * 0.7); $y++) {
            $run = 0;
            for ($x = $tx0; $x <= $tx1 + 1; $x++) {
                if (($dist[$y][$x] ?? 0) > $strong) {
                    $run++;
                } elseif ($run > 0) {
                    $strokes[] = $run;
                    $run = 0;
                }
            }
        }
        sort($strokes);
        $stroke = $strokes ? $strokes[intdiv(count($strokes), 2)] : 1;

        // The letters alone, black on white, in FontMatcher's comparison box
        $iw = $tx1 - $tx0 + 1;
        $ih = $ty1 - $ty0 + 1;
        $step = max(1, (int) ceil(sqrt($iw * $ih / 250000)));
        $ink = imagecreatetruecolor(max(1, intdiv($iw, $step)), max(1, intdiv($ih, $step)));
        $full = max(1.0, 0.85 * $maxD - 6);
        for ($y = 0; $y < imagesy($ink); $y++) {
            for ($x = 0; $x < imagesx($ink); $x++) {
                $g = (int) round(255 * (1 - min(1.0, max(0.0, (($dist[$ty0 + $y * $step][$tx0 + $x * $step] ?? 0) - 6) / $full))));
                imagesetpixel($ink, $x, $y, ($g << 16) | ($g << 8) | $g);
            }
        }
        [$nw, $nh] = FontMatcher::boxSize($iw, $ih);
        $cov = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($cov, $ink, 0, 0, 0, 0, $nw, $nh, imagesx($ink), imagesy($ink));
        imagefilter($cov, IMG_FILTER_GAUSSIAN_BLUR);
        unset($ink);

        return [
            'target' => ['cov' => $cov, 'nw' => $nw, 'nh' => $nh, 'w' => $iw, 'above' => $capH, 'below' => max(0, $ty1 - $baseline), 'bold' => $stroke / $capH >= 0.17],
            'x0' => $tx0, 'y0' => $ty0, 'x1' => $tx1, 'y1' => $ty1,
            'baseline' => $baseline,
            'capH' => $capH,
            'ink' => $sum[3] ? sprintf('#%02x%02x%02x', intdiv($sum[0], $sum[3]), intdiv($sum[1], $sum[3]), intdiv($sum[2], $sum[3])) : '#111111',
            'bold' => $stroke / $capH >= 0.17,
            'bg' => [$br, $bg, $bb],
            'uniform' => $spread < 8,
            'threshold' => $threshold,
        ];
    }

    /**
     * A copy of the area around the line with the letters painted over in the colours
     * around them (flat colour, or a blend of the four edges for gradients and photos).
     *
     * @return array{0: GdImage, 1: int, 2: int}
     */
    private function cover(array $l): array
    {
        $m = max(4, (int) round($l['capH'] * 0.12));
        [$x0, $y0, $x1, $y1] = $this->clampBox($l['x0'] - $m, $l['y0'] - $m, $l['x1'] + $m, $l['y1'] + $m);
        [$x0, $y0, $x1, $y1] = $this->cleanBox($x0, $y0, $x1, $y1, $l['capH']);
        $w = $x1 - $x0 + 1;
        $h = $y1 - $y0 + 1;
        $patch = imagecreatetruecolor($w, $h);
        imagecopy($patch, $this->img, 0, 0, $x0, $y0, $w, $h);

        [$bgAt] = $this->backdrop($patch, 0, 0, $w - 1, $h - 1);
        $t = 18;
        $hit = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($patch, $x, $y);
                [$mr, $mg, $mb] = $bgAt($x, $y);
                if (max(abs((($c >> 16) & 255) - $mr), abs((($c >> 8) & 255) - $mg), abs(($c & 255) - $mb)) > $t) {
                    // grow by 2 px to catch the soft edge of every letter
                    for ($dy = -2; $dy <= 2; $dy++) {
                        for ($dx = -2; $dx <= 2; $dx++) {
                            $hit[$y + $dy][$x + $dx] = true;
                        }
                    }
                }
            }
        }

        // Paint the letters with the backdrop model (exact on flat colours and gradients)
        foreach ($hit as $y => $cols) {
            if ($y < 0 || $y >= $h) {
                continue;
            }
            foreach ($cols as $x => $_) {
                if ($x < 0 || $x >= $w) {
                    continue;
                }
                [$r, $g, $b] = $bgAt($x, $y);
                imagesetpixel($patch, $x, $y, imagecolorallocate($patch, (int) round($r), (int) round($g), (int) round($b)));
            }
        }

        return [$patch, $x0, $y0];
    }

    /**
     * The font of every line whose words are known (see FontMatcher). Lines it cannot tell
     * (one letter, placeholders) keep the simple choice made in textLayer().
     *
     * @return array<int, string> item index => font key
     */
    private function findFonts(array $items, array $lines, bool $known): array
    {
        if (! $known || ! config('deepshot.fonts.match', true)) {
            return [];
        }
        $order = array_keys(array_filter($lines));
        usort($order, fn ($a, $b) => mb_strlen(trim((string) ($items[$b]['text'] ?? ''))) <=> mb_strlen(trim((string) ($items[$a]['text'] ?? ''))));

        $matcher = new FontMatcher;
        $fonts = [];
        foreach ($order as $n) {
            $text = trim((string) ($items[$n]['text'] ?? ''));
            $line = $lines[$n];
            if ($text === '' || ! isset($line['target'])) {
                continue;
            }
            try {
                $found = $matcher->match($text, $line['target'], $items[$n]);
            } catch (\Throwable $e) {
                Log::warning('Image import: font match failed', ['error' => $e->getMessage()]);
                $found = null;
            }
            if ($found !== null) {
                $fonts[$n] = $found['key'];
            }
        }

        return $fonts;
    }

    /** Editable text layer sized so its letters sit where the old ones were. */
    private function textLayer(array $l, array $item, string $text, bool $known): array
    {
        $family = in_array($item['family'] ?? '', ['sans', 'serif', 'mono'], true) ? $item['family'] : 'sans';
        $bold = is_bool($item['bold'] ?? null) ? $item['bold'] : $l['bold'];
        $font = ($l['font'] ?? '') ?: $family.($bold ? '-bold' : '');
        $path = Fonts::path($font);

        // Size: the letter height above the baseline must match
        $probe = $known ? $text : 'H';
        $box = imagettfbbox(100 * self::PT_PER_PX, 0, $path, $probe);
        $size = round(max(4, min(1000, $l['capH'] * 100 / max(1, -$box[7]))), 1);
        $pt = $size * self::PT_PER_PX;

        // Width: small letter-spacing change so the words fill the same width
        $inkW = $l['x1'] - $l['x0'] + 1;
        $spacing = 0.0;
        $chars = mb_strlen($text);
        if ($known && $chars > 1) {
            $box = imagettfbbox($pt, 0, $path, $text);
            $spacing = ($inkW - ($box[2] - $box[0])) / ($chars - 1);
            $spacing = round(max(-0.08 * $size, min(0.2 * $size, $spacing)), 1);
            if (abs($spacing) < 0.3) {
                $spacing = 0.0;
            }
        }

        // Height: same baseline rule as the renderer (line height 1.2, top aligned)
        $box = imagettfbbox($pt, 0, $path, 'ÀHgjy|');
        $ascent = -$box[7];
        $descent = $box[1];
        $lh = $size * 1.2;
        $y = (int) round($l['baseline'] + 1 - (($lh - ($ascent + $descent)) / 2 + $ascent));

        $align = in_array($item['align'] ?? '', ['left', 'center', 'right'], true) ? $item['align'] : $this->guessAlign($l);
        // Room for slightly longer words, kept inside the canvas
        $slack = (int) round($size * 0.6);
        $mid = ($l['x0'] + $l['x1'] + 1) / 2;
        [$x, $w] = match ($align) {
            'center' => [(int) round($mid - $inkW / 2 - min($slack, $mid - $inkW / 2, $this->W - $mid - $inkW / 2)), 0],
            'right' => [max(0, $l['x1'] + 1 - $inkW - $slack), 0],
            default => [$l['x0'], 0],
        };
        $w = match ($align) {
            'center' => (int) round(2 * ($mid - $x)),
            'right' => $l['x1'] + 1 - $x,
            default => min($this->W - $l['x0'], $inkW + $slack),
        };
        $w = max($w, $inkW);

        return [
            'type' => 'text',
            'name' => $known ? 'Text · '.mb_substr($text, 0, 30) : $text,
            'text' => $text,
            'font' => $font,
            'size' => $size,
            'color' => $l['ink'],
            'align' => $align,
            'valign' => 'top',
            'lineHeight' => 1.2,
            'letterSpacing' => $spacing,
            'x' => $x, 'y' => $y, 'w' => max(8, $w), 'h' => (int) ceil($lh) + 2,
        ];
    }

    private function guessAlign(array $l): string
    {
        $mid = ($l['x0'] + $l['x1']) / 2;
        if (abs($mid - $this->W / 2) < $this->W * 0.02 && $l['x0'] > $this->W * 0.08) {
            return 'center';
        }
        if ($l['x0'] > $this->W * 0.55 && $this->W - $l['x1'] < $this->W * 0.12) {
            return 'right';
        }

        return 'left';
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Grows a box one pixel at a time on every side whose edge still cuts through a letter
     * (a sharp colour step along the edge), so the backdrop model is built from clean edges.
     */
    private function cleanBox(int $x0, int $y0, int $x1, int $y1, int $limit): array
    {
        for ($i = 0; $i < $limit; $i++) {
            $grew = false;
            if ($y0 > 0 && $this->cuts($x0, $x1, $y0, true)) {
                $y0--;
                $grew = true;
            }
            if ($y1 < $this->H - 1 && $this->cuts($x0, $x1, $y1, true)) {
                $y1++;
                $grew = true;
            }
            if ($x0 > 0 && $this->cuts($y0, $y1, $x0, false)) {
                $x0--;
                $grew = true;
            }
            if ($x1 < $this->W - 1 && $this->cuts($y0, $y1, $x1, false)) {
                $x1++;
                $grew = true;
            }
            if (! $grew) {
                break;
            }
        }

        return [$x0, $y0, $x1, $y1];
    }

    /** True when a row ($row) or column of pixels has a sharp step (an edge of a letter or line). */
    private function cuts(int $from, int $to, int $at, bool $row): bool
    {
        $prev = null;
        for ($i = $from; $i <= $to; $i++) {
            $c = $row ? imagecolorat($this->img, $i, $at) : imagecolorat($this->img, $at, $i);
            if ($prev !== null && max(abs((($c >> 16) & 255) - (($prev >> 16) & 255)), abs((($c >> 8) & 255) - (($prev >> 8) & 255)), abs(($c & 255) - ($prev & 255))) > 28) {
                return true;
            }
            $prev = $c;
        }

        return false;
    }

    /**
     * Backdrop model of a box from its four edges: the colour each inside pixel would have
     * without the text (exact for flat colours and straight gradients), and how rough the
     * edges are (photos and textures are rough).
     *
     * @return array{0: \Closure(int, int): array{0: float, 1: float, 2: float}, 1: float}
     */
    public static function backdrop(GdImage $im, int $x0, int $y0, int $x1, int $y1): array
    {
        $w = $x1 - $x0 + 1;
        $h = $y1 - $y0 + 1;
        $rgb = function (int $x, int $y) use ($im): array {
            $c = imagecolorat($im, $x, $y);

            return [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
        };
        $L = $R = $T = $B = [];
        for ($y = 0; $y < $h; $y++) {
            $L[$y] = $rgb($x0, $y0 + $y);
            $R[$y] = $rgb($x1, $y0 + $y);
        }
        for ($x = 0; $x < $w; $x++) {
            $T[$x] = $rgb($x0 + $x, $y0);
            $B[$x] = $rgb($x0 + $x, $y1);
        }

        $steps = $rough = 0;
        foreach ([$L, $R, $T, $B] as $edge) {
            for ($i = 1, $n = count($edge); $i < $n; $i++) {
                $rough += max(abs($edge[$i][0] - $edge[$i - 1][0]), abs($edge[$i][1] - $edge[$i - 1][1]), abs($edge[$i][2] - $edge[$i - 1][2]));
                $steps++;
            }
        }

        $model = function (int $x, int $y) use ($L, $R, $T, $B, $w, $h): array {
            $fx = $w > 1 ? $x / ($w - 1) : 0;
            $fy = $h > 1 ? $y / ($h - 1) : 0;
            $out = [];
            for ($k = 0; $k < 3; $k++) {
                $across = $L[$y][$k] + ($R[$y][$k] - $L[$y][$k]) * $fx;
                $down = $T[$x][$k] + ($B[$x][$k] - $T[$x][$k]) * $fy;
                $out[$k] = ($across + $down) / 2;
            }

            return $out;
        };

        return [$model, $steps ? $rough / $steps : 0];
    }

    /** Median colour of a box's edge and how much the edge varies. @return array{0:int,1:int,2:int,3:float} */
    private function borderColor(int $x0, int $y0, int $x1, int $y1): array
    {
        $pts = [];
        $stepX = max(1, intdiv($x1 - $x0, 200));
        $stepY = max(1, intdiv($y1 - $y0, 200));
        for ($x = $x0; $x <= $x1; $x += $stepX) {
            $pts[] = imagecolorat($this->img, $x, $y0);
            $pts[] = imagecolorat($this->img, $x, $y1);
        }
        for ($y = $y0; $y <= $y1; $y += $stepY) {
            $pts[] = imagecolorat($this->img, $x0, $y);
            $pts[] = imagecolorat($this->img, $x1, $y);
        }
        $ch = [[], [], []];
        foreach ($pts as $c) {
            $ch[0][] = ($c >> 16) & 255;
            $ch[1][] = ($c >> 8) & 255;
            $ch[2][] = $c & 255;
        }
        $med = array_map(function ($v) {
            sort($v);

            return $v[intdiv(count($v), 2)];
        }, $ch);
        $spread = 0;
        foreach ($pts as $c) {
            $spread += max(abs((($c >> 16) & 255) - $med[0]), abs((($c >> 8) & 255) - $med[1]), abs(($c & 255) - $med[2]));
        }

        return [$med[0], $med[1], $med[2], $spread / max(1, count($pts))];
    }

    private function clampBox(int $x0, int $y0, int $x1, int $y1): array
    {
        return [max(0, $x0), max(0, $y0), min($this->W - 1, $x1), min($this->H - 1, $y1)];
    }

    private function hex(array $rgb): string
    {
        return sprintf('#%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2]);
    }
}
