<?php

namespace App\Services\ImageImport;

use App\Models\Asset;
use App\Rendering\Fonts;
use App\Rendering\GoogleFonts;
use GdImage;

/**
 * Finds the font a line of text in an image was set in.
 *
 * 1. Shortlist: fonts whose shape for these exact words (width against height, depth of
 *    descenders) is close to what the image shows. Candidates are the AI's guesses (when the
 *    AI reads the words), fonts the admin uploaded, the most used Google Fonts and the free
 *    twins of common paid fonts.
 * 2. Compare: each shortlisted font draws the words; the drawing and the letters in the image
 *    are scaled to the same box and compared pixel by pixel. The closest one wins.
 * 3. Weight and italic of the winning family are tried around the best one.
 *
 * Fonts that won earlier lines get a small bonus: a design rarely uses more than a few fonts.
 */
class FontMatcher
{
    /** Height of the box letters are compared in (width follows the line's shape). */
    public const NH = 40;

    private const MAX_NW = 640;

    /** How many shortlisted fonts are drawn and compared per line. */
    private const FINALISTS = 10;

    /** Families always in the shortlist: free twins of the fonts people use most. */
    private const COMMON = ['Arimo', 'Tinos', 'Carlito', 'Caladea', 'Cousine', 'Gelasio', 'Inter', 'Roboto', 'Open Sans', 'Lato', 'Montserrat', 'Poppins', 'Noto Sans'];

    /** Google families per category compared when nothing says what kind of font it is. */
    private const POOL = ['sans' => 30, 'serif' => 14, 'display' => 12, 'handwriting' => 8, 'mono' => 3];

    /** @var array<string, array> candidate id => candidate that won an earlier line */
    private array $winners = [];

    /** @var array<string, array{0: float, 1: float, 2: float, 3: float}|null> */
    private array $boxes = [];

    /** @var list<array>|null fonts the admin uploaded */
    private ?array $uploaded = null;

    private float $deadline;

    public function __construct(float $budgetSeconds = 100)
    {
        $this->deadline = microtime(true) + $budgetSeconds;
    }

    /**
     * Every style the importer may compare before it knows anything (for `deepshot:fonts --warm`).
     *
     * @return list<array{0: string, 1: int, 2: bool}>
     */
    public static function warmList(): array
    {
        $families = self::COMMON;
        foreach (self::POOL as $category => $count) {
            $families = array_merge($families, GoogleFonts::popular($category, $count));
        }
        $styles = [];
        foreach (array_unique($families) as $family) {
            foreach ([400, 700] as $weight) {
                $styles[] = [$family, $weight, false];
            }
        }

        return $styles;
    }

    /**
     * The font for one line.
     *
     * @param  array{cov: GdImage, nw: int, nh: int, w: int, above: int, below: int, bold: bool}  $target  the letters as measured in the image
     * @param  array{font?: string, free_font?: string, weight?: ?int, italic?: ?bool, family?: string}  $hint  what the AI said (may be empty)
     * @return array{key: string, label: string, score: float}|null null when the words are too short to tell
     */
    public function match(string $text, array $target, array $hint = []): ?array
    {
        $text = trim($text);
        if (preg_match_all('/[\p{L}\p{N}]/u', $text) < 2 || $target['above'] < 4 || $target['w'] < 6) {
            return null;
        }

        $late = microtime(true) > $this->deadline;
        $weight = (int) ($hint['weight'] ?? 0) ?: ($target['bold'] ? 700 : 400);
        $italic = (bool) ($hint['italic'] ?? false);

        [$hinted, $category] = $this->hinted($hint, $weight, $italic);
        $candidates = $hinted + $this->winners;
        if (! $late) {
            $candidates += $this->pool($category, $weight, $italic);
        }
        $candidates = $this->withFiles($candidates);
        if ($candidates === []) {
            return null;
        }

        // 1. Shortlist by shape
        $ratio = $target['w'] / max(1, $target['above']);
        $depth = $target['below'] / max(1, $target['above']);
        $shape = [];
        foreach ($candidates as $id => $c) {
            $box = $this->box($c['path'], $text);
            if ($box === null) {
                continue;
            }
            [$w, $top, $bottom] = $box;
            $shape[$id] = abs(log(max(0.01, $w / max(1, $top)) / max(0.01, $ratio))) + 0.6 * abs($bottom / max(1, $top) - $depth);
        }
        asort($shape);
        $keep = array_slice(array_keys($shape), 0, $late ? 4 : self::FINALISTS);
        foreach (array_keys($hinted + $this->winners) as $id) {
            if (isset($shape[$id]) && ! in_array($id, $keep, true)) {
                $keep[] = $id;
            }
        }

        // 2. Compare the drawn words with the image
        $best = null;
        foreach ($keep as $id) {
            $score = $this->score($candidates[$id], $text, $target, $shape[$id]);
            $score += isset($this->winners[$id]) ? 0.015 : 0;
            $score += isset($hinted[$id]) ? 0.01 : 0;
            if ($best === null || $score > $best[1]) {
                $best = [$id, $score];
            }
        }
        if ($best === null) {
            return null;
        }

        // 3. Weight and italic of the winning Google family
        $winner = $candidates[$best[0]];
        if (! $late && $winner['google'] !== null) {
            [$family, $w, $i] = $winner['google'];
            foreach ($this->siblings($family, $w, $i) as $id => $sibling) {
                $box = $this->box($sibling['path'], $text);
                if ($box === null) {
                    continue;
                }
                $shapeScore = abs(log(max(0.01, $box[0] / max(1, $box[1])) / max(0.01, $ratio))) + 0.6 * abs($box[2] / max(1, $box[1]) - $depth);
                $score = $this->score($sibling, $text, $target, $shapeScore) + (isset($this->winners[$id]) ? 0.015 : 0);
                if ($score > $best[1] + 0.004) {
                    $best = [$id, $score];
                    $winner = $sibling;
                }
            }
        }

        $key = $this->key($winner);
        if ($key === null) {
            return null;
        }
        $this->winners[$winner['id']] = $winner;

        return ['key' => $key, 'label' => $winner['label'], 'score' => round($best[1], 3)];
    }

    /**
     * Candidates named by the AI: the font it saw and its free stand-in, at the weight it saw.
     *
     * @return array{0: array<string, array>, 1: ?string} [candidates, category to search]
     */
    private function hinted(array $hint, int $weight, bool $italic): array
    {
        $candidates = [];
        $category = match ($hint['family'] ?? '') {
            'serif' => 'serif', 'mono' => 'mono', 'sans' => 'sans', default => null,
        };

        foreach ([$hint['font'] ?? '', $hint['free_font'] ?? ''] as $name) {
            $found = is_string($name) ? GoogleFonts::resolve($name) : null;
            if ($found === null) {
                continue;
            }
            $w = $found['weight'] ?? $weight;
            $i = $found['italic'] ?? $italic;
            if ($found['builtin'] !== null) {
                $c = $this->builtin($found['builtin'], $w >= 600);
                $candidates[$c['id']] = $c;

                continue;
            }
            $entry = GoogleFonts::find($found['family']);
            $category = $entry['category'] ?? $category;
            foreach ([$w, $w >= 600 ? $w - 200 : $w + 200] as $tryWeight) {
                $c = $this->google($entry, $tryWeight, $i);
                $candidates[$c['id']] = $c;
            }
        }

        return [$candidates, $category];
    }

    /** @return array<string, array> */
    private function pool(?string $category, int $weight, bool $italic): array
    {
        $families = self::COMMON;
        if ($category !== null && $category !== 'sans') {
            $families = array_merge($families, GoogleFonts::popular($category, 40));
        } elseif ($category === 'sans') {
            $families = array_merge($families, GoogleFonts::popular('sans', 40), GoogleFonts::popular('display', 10));
        } else {
            foreach (self::POOL as $cat => $count) {
                $families = array_merge($families, GoogleFonts::popular($cat, $count));
            }
        }

        $pool = [];
        foreach (array_unique($families) as $family) {
            if ($entry = GoogleFonts::find($family)) {
                $c = $this->google($entry, $weight, $italic);
                $pool[$c['id']] = $c;
            }
        }
        foreach (['sans', 'serif', 'mono'] as $builtin) {
            $c = $this->builtin($builtin, $weight >= 600);
            $pool[$c['id']] = $c;
        }
        foreach ($this->uploaded() as $c) {
            $pool[$c['id']] = $c;
        }

        return $pool;
    }

    /** Other weights (±300) and the italic / upright twin of a Google family's style. */
    private function siblings(string $family, int $weight, bool $italic): array
    {
        $entry = GoogleFonts::find($family);
        if ($entry === null) {
            return [];
        }
        $list = [];
        foreach ($italic ? $entry['italics'] : $entry['weights'] as $w) {
            if ($w !== $weight && abs($w - $weight) <= 300) {
                $c = $this->google($entry, $w, $italic);
                $list[$c['id']] = $c;
            }
        }
        $other = $italic ? $entry['weights'] : $entry['italics'];
        if (in_array($weight, $other, true)) {
            $c = $this->google($entry, $weight, ! $italic);
            $list[$c['id']] = $c;
        }

        return $this->withFiles($list);
    }

    private function google(array $entry, int $weight, bool $italic): array
    {
        [$weight, $italic] = GoogleFonts::nearest($entry, $weight, $italic);

        return [
            'id' => 'g:'.GoogleFonts::id($entry['family'], $weight, $italic),
            'google' => [$entry['family'], $weight, $italic],
            'key' => null,
            'path' => null,
            'label' => GoogleFonts::label($entry['family'], $weight, $italic),
        ];
    }

    private function builtin(string $name, bool $bold): array
    {
        $key = $name.($bold ? '-bold' : '');
        $key = array_key_exists($key, Fonts::BUILT_IN) ? $key : 'sans';

        return ['id' => 'b:'.$key, 'google' => null, 'key' => $key, 'path' => Fonts::path($key), 'label' => Fonts::BUILT_IN[$key]];
    }

    /** Fonts the admin uploaded themselves (Google ones are compared through the catalogue). */
    private function uploaded(): array
    {
        if ($this->uploaded === null) {
            $this->uploaded = [];
            foreach (Asset::where('kind', 'font')->whereNull('source')->latest()->limit(60)->get() as $asset) {
                if (is_file($asset->absolutePath())) {
                    $this->uploaded[] = ['id' => 'a:'.$asset->id, 'google' => null, 'key' => $asset->fontKey(), 'path' => $asset->absolutePath(), 'label' => $asset->name];
                }
            }
        }

        return $this->uploaded;
    }

    /** Fill in local font files (downloading missing Google styles); candidates without one are dropped. */
    private function withFiles(array $candidates): array
    {
        $styles = [];
        foreach ($candidates as $c) {
            if ($c['path'] === null && $c['google'] !== null) {
                $styles[] = $c['google'];
            }
        }
        $files = $styles ? GoogleFonts::files($styles) : [];

        foreach ($candidates as $id => $c) {
            if ($c['path'] === null && $c['google'] !== null) {
                $candidates[$id]['path'] = $files[GoogleFonts::id(...$c['google'])] ?? null;
            }
            if ($candidates[$id]['path'] === null) {
                unset($candidates[$id]);
            }
        }

        return $candidates;
    }

    /** Layer font key of the winner; a Google style becomes a library font now. */
    private function key(array $c): ?string
    {
        if ($c['key'] !== null) {
            return $c['key'];
        }
        $asset = GoogleFonts::asset(...$c['google']);

        return $asset?->fontKey();
    }

    /**
     * Width, height above the baseline, depth below it and left bearing of the words at 100 px.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private function box(string $path, string $text): ?array
    {
        $key = $path.'|'.$text;
        if (! array_key_exists($key, $this->boxes)) {
            $b = @imagettfbbox(75, 0, $path, $text);
            $this->boxes[$key] = $b === false || $b[2] - $b[0] <= 0 || -$b[7] <= 0
                ? null
                : [(float) ($b[2] - $b[0]), (float) -$b[7], (float) max(0, $b[1]), (float) $b[0]];
        }

        return $this->boxes[$key];
    }

    /** How alike the drawn words and the image are (0…1), less a little for a different shape. */
    private function score(array $c, string $text, array $target, float $shape): float
    {
        $drawn = $this->draw($c['path'], $text, $target['nw'], $target['nh']);
        if ($drawn === null) {
            return -1.0;
        }
        $same = self::overlap($drawn, $target['cov'], $target['nw'], $target['nh']);
        unset($drawn);

        return $same - 0.6 * $shape;
    }

    /** The words drawn in this font, cut to their ink and scaled to the comparison box (black on white). */
    private function draw(string $path, string $text, int $nw, int $nh): ?GdImage
    {
        $box = $this->box($path, $text);
        if ($box === null) {
            return null;
        }
        [$w, $top, $bottom, $left] = $box;
        $f = 1.5 * $nh / max(1, $top + $bottom);
        $pad = 6;
        $cw = (int) ceil($w * $f) + 2 * $pad;
        $ch = (int) ceil(($top + $bottom) * $f) + 2 * $pad;
        if ($cw > 4000 || $ch > 400) {
            return null;
        }

        $im = imagecreatetruecolor($cw, $ch);
        imagefilledrectangle($im, 0, 0, $cw - 1, $ch - 1, 0xFFFFFF);
        imagettftext($im, 75 * $f, 0, (int) round($pad - $left * $f), (int) round($pad + $top * $f), 0x000000, $path, $text);

        // The real ink box (the font's box is only close): scan in from each side
        $dark = fn (int $x, int $y) => (imagecolorat($im, $x, $y) & 0xFF) < 200;
        $x0 = 0;
        $x1 = $cw - 1;
        $y0 = 0;
        $y1 = $ch - 1;
        for (; $y0 < $ch - 1 && ! self::rowHas($im, $y0, $cw, $dark); $y0++);
        for (; $y1 > $y0 && ! self::rowHas($im, $y1, $cw, $dark); $y1--);
        for (; $x0 < $cw - 1 && ! self::colHas($im, $x0, $y0, $y1, $dark); $x0++);
        for (; $x1 > $x0 && ! self::colHas($im, $x1, $y0, $y1, $dark); $x1--);
        if ($x1 - $x0 < 2 || $y1 - $y0 < 2) {
            return null;
        }

        $out = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($out, $im, 0, 0, $x0, $y0, $nw, $nh, $x1 - $x0 + 1, $y1 - $y0 + 1);
        imagefilter($out, IMG_FILTER_GAUSSIAN_BLUR);

        return $out;
    }

    private static function rowHas(GdImage $im, int $y, int $w, callable $dark): bool
    {
        for ($x = 0; $x < $w; $x++) {
            if ($dark($x, $y)) {
                return true;
            }
        }

        return false;
    }

    private static function colHas(GdImage $im, int $x, int $y0, int $y1, callable $dark): bool
    {
        for ($y = $y0; $y <= $y1; $y++) {
            if ($dark($x, $y)) {
                return true;
            }
        }

        return false;
    }

    /** Soft overlap of two black-on-white pictures of the same size: shared ink ÷ all ink. */
    public static function overlap(GdImage $a, GdImage $b, int $w, int $h): float
    {
        $both = 0;
        $either = 0;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $ia = 255 - (imagecolorat($a, $x, $y) & 0xFF);
                $ib = 255 - (imagecolorat($b, $x, $y) & 0xFF);
                $both += min($ia, $ib);
                $either += max($ia, $ib);
            }
        }

        return $either > 0 ? $both / $either : 0.0;
    }

    /** Size of the comparison box for a line of $w × $h pixels of ink. @return array{0: int, 1: int} */
    public static function boxSize(int $w, int $h): array
    {
        $nh = self::NH;
        $nw = (int) round($nh * $w / max(1, $h));
        if ($nw > self::MAX_NW) {
            $nw = self::MAX_NW;
            $nh = max(12, (int) round(self::MAX_NW * $h / max(1, $w)));
        }

        return [max(4, $nw), $nh];
    }
}
