<?php

namespace App\Rendering;

use App\Models\Asset;
use App\Services\AssetFiles;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The Google Fonts library (about 1,900 free families, SIL Open Font License / Apache):
 * the catalogue ships with the app (resources/fonts/google-fonts.json, refreshed with
 * `php artisan deepshot:fonts --catalog`), the font files are downloaded on first use.
 *
 * Files come only from fonts.googleapis.com / fonts.gstatic.com and are checked like every
 * uploaded font. They are kept in storage/app/font-cache (not in backups); a font becomes a
 * library font (an Asset, listed in the editor) only when a template uses it.
 *
 * Paid fonts (Microsoft Office, Apple, Adobe…) are not downloadable: TWINS maps the common
 * ones to the free family that looks the most like them (same widths where one exists).
 */
class GoogleFonts
{
    public const CATEGORIES = ['s' => 'sans', 'r' => 'serif', 'd' => 'display', 'h' => 'handwriting', 'm' => 'mono'];

    public const WEIGHTS = [
        100 => 'Thin', 200 => 'ExtraLight', 300 => 'Light', 400 => 'Regular', 500 => 'Medium',
        600 => 'SemiBold', 700 => 'Bold', 800 => 'ExtraBold', 900 => 'Black',
    ];

    /**
     * Paid / system fonts → closest free family (letters and widths alike). "=key" is a built-in font.
     * Keys are lower case without spaces or dashes.
     */
    public const TWINS = [
        'arial' => 'Arimo', 'helvetica' => 'Arimo', 'liberationsans' => 'Arimo', 'arialmt' => 'Arimo',
        'helveticaneue' => 'Inter', 'sfpro' => 'Inter', 'sfprodisplay' => 'Inter', 'sfprotext' => 'Inter',
        'sanfrancisco' => 'Inter', 'systemui' => 'Inter', 'applesystem' => 'Inter', 'sfuidisplay' => 'Inter', 'sfuitext' => 'Inter',
        'timesnewroman' => 'Tinos', 'times' => 'Tinos', 'liberationserif' => 'Tinos', 'timesnewromanpsmt' => 'Tinos',
        'couriernew' => 'Cousine', 'courier' => 'Cousine', 'liberationmono' => 'Cousine', 'lucidaconsole' => 'Cousine',
        'calibri' => 'Carlito', 'cambria' => 'Caladea', 'georgia' => 'Gelasio',
        'segoeui' => 'Open Sans', 'segoe' => 'Open Sans', 'tahoma' => 'PT Sans', 'verdana' => '=sans', 'dejavusans' => '=sans',
        'menlo' => '=mono', 'dejavusansmono' => '=mono', 'monaco' => 'Cousine', 'consolas' => 'Inconsolata', 'sfmono' => 'Roboto Mono',
        'comicsansms' => 'Comic Neue', 'comicsans' => 'Comic Neue', 'impact' => 'Anton', 'arialblack' => 'Archivo Black',
        'arialnarrow' => 'Archivo Narrow', 'trebuchetms' => 'Fira Sans', 'trebuchet' => 'Fira Sans', 'centurygothic' => 'Questrial',
        'garamond' => 'EB Garamond', 'adobegaramond' => 'EB Garamond', 'adobegaramondpro' => 'EB Garamond',
        'franklingothic' => 'Libre Franklin', 'itcfranklingothic' => 'Libre Franklin', 'futura' => 'Jost', 'futurapt' => 'Jost',
        'avenir' => 'Nunito Sans', 'avenirnext' => 'Nunito Sans', 'proximanova' => 'Montserrat', 'gotham' => 'Montserrat',
        'myriad' => 'Source Sans 3', 'myriadpro' => 'Source Sans 3', 'circular' => 'DM Sans', 'circularstd' => 'DM Sans',
        'productsans' => 'Poppins', 'bahnschrift' => 'Barlow', 'din' => 'Barlow', 'dinpro' => 'Barlow', 'dinnext' => 'Barlow',
        'rockwell' => 'Arvo', 'baskerville' => 'Libre Baskerville', 'baskervilleoldface' => 'Libre Baskerville',
        'bodoni' => 'Bodoni Moda', 'bodonimt' => 'Bodoni Moda', 'didot' => 'Playfair Display', 'trajan' => 'Cinzel', 'trajanpro' => 'Cinzel',
        'gillsans' => 'Cabin', 'gillsansmt' => 'Cabin', 'brushscript' => 'Yellowtail', 'brushscriptmt' => 'Yellowtail',
        'lucidahandwriting' => 'Dancing Script', 'segoescript' => 'Dancing Script', 'palatino' => 'Gelasio', 'palatinolinotype' => 'Gelasio',
        'bookantiqua' => 'Gelasio', 'centuryschoolbook' => 'Gelasio',
    ];

    /** Style words removed from a font's name when the full name is not a family ("Montserrat SemiBold"). */
    private const STYLE_WORDS = [
        'thin' => 100, 'hairline' => 100, 'extralight' => 200, 'ultralight' => 200, 'light' => 300, 'book' => 400,
        'regular' => 400, 'normal' => 400, 'roman' => 400, 'medium' => 500, 'semibold' => 600, 'demibold' => 600, 'demi' => 600,
        'bold' => 700, 'extrabold' => 800, 'ultrabold' => 800, 'heavy' => 900, 'black' => 900,
        'italic' => 0, 'oblique' => 0, 'mt' => 0, 'pro' => 0, 'std' => 0, 'ps' => 0,
    ];

    /** Largest font file accepted from Google (the biggest families are a few MB). */
    private const MAX_BYTES = 12 * 1024 * 1024;

    /** @var array<string, array>|null family key => entry */
    private static ?array $catalog = null;

    /** Whether the server may download fonts (DS_FONT_DOWNLOAD=false turns it off). */
    public static function enabled(): bool
    {
        return (bool) config('deepshot.fonts.download', true);
    }

    /**
     * @return array<string, array{family: string, category: string, weights: list<int>, italics: list<int>, rank: int, latin: bool}>
     */
    public static function catalog(): array
    {
        if (self::$catalog !== null) {
            return self::$catalog;
        }

        $data = json_decode((string) @file_get_contents(self::catalogPath()), true);
        $list = [];
        foreach ((array) ($data['families'] ?? []) as $row) {
            if (! is_array($row) || ! is_string($row[0] ?? null)) {
                continue;
            }
            $list[self::norm($row[0])] = [
                'family' => $row[0],
                'category' => self::CATEGORIES[$row[1] ?? 's'] ?? 'sans',
                'weights' => array_map('intval', (array) ($row[2] ?? [400])),
                'italics' => array_map('intval', (array) ($row[3] ?? [])),
                'rank' => (int) ($row[4] ?? 9999),
                'latin' => (bool) ($row[5] ?? true),
            ];
        }

        return self::$catalog = $list;
    }

    public static function catalogPath(): string
    {
        return resource_path('fonts/google-fonts.json');
    }

    /** Catalogue entry of an exact family name (capitals and spaces ignored). */
    /**
     * "Montserrat SemiBold Italic" → ["Montserrat", 600, true]. Names without style words are
     * a family of their own at 400.
     *
     * @return array{0: string, 1: int, 2: bool}
     */
    public static function splitStyle(string $name): array
    {
        $words = preg_split('/[\s_-]+/', trim($name)) ?: [];
        $weight = null;
        $italic = false;
        while (count($words) > 1) {
            $last = self::norm(end($words));
            if (! array_key_exists($last, self::STYLE_WORDS)) {
                break;
            }
            if (self::STYLE_WORDS[$last] > 0) {
                $weight ??= self::STYLE_WORDS[$last];
            }
            $italic = $italic || in_array($last, ['italic', 'oblique'], true);
            array_pop($words);
        }

        return [implode(' ', $words) ?: trim($name), $weight ?? 400, $italic];
    }

    public static function find(string $family): ?array
    {
        return self::catalog()[self::norm($family)] ?? null;
    }

    /**
     * What a font name means here: a Google family (exact, or the free twin of a paid font),
     * a built-in font, or nothing. Style words in the name give the weight / italic.
     *
     * @return array{family: ?string, builtin: ?string, weight: ?int, italic: ?bool, twin: bool}|null
     */
    public static function resolve(string $name): ?array
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 80) {
            return null;
        }

        $weight = null;
        $italic = null;
        $words = preg_split('/[\s_-]+/', $name) ?: [];

        for ($drop = 0; $drop <= count($words); $drop++) {
            $base = implode(' ', array_slice($words, 0, count($words) - $drop));
            if ($drop > 0) {
                // Only style words may be dropped from the end of the name
                $last = self::norm($words[count($words) - $drop]);
                if (! array_key_exists($last, self::STYLE_WORDS)) {
                    break;
                }
                if (self::STYLE_WORDS[$last] > 0) {
                    $weight ??= self::STYLE_WORDS[$last];
                }
                if (in_array($last, ['italic', 'oblique'], true)) {
                    $italic = true;
                }
            }
            if ($base === '') {
                break;
            }
            if ($entry = self::find($base)) {
                return ['family' => $entry['family'], 'builtin' => null, 'weight' => $weight, 'italic' => $italic, 'twin' => false];
            }
            $twin = self::TWINS[self::norm($base)] ?? null;
            if ($twin !== null && str_starts_with($twin, '=')) {
                return ['family' => null, 'builtin' => substr($twin, 1), 'weight' => $weight, 'italic' => $italic, 'twin' => true];
            }
            if ($twin !== null && ($entry = self::find($twin))) {
                return ['family' => $entry['family'], 'builtin' => null, 'weight' => $weight, 'italic' => $italic, 'twin' => true];
            }
        }

        return null;
    }

    /**
     * The style of a family closest to the one asked for.
     *
     * @return array{0: int, 1: bool} [weight, italic]
     */
    public static function nearest(array $entry, int $weight, bool $italic): array
    {
        $italic = $italic && $entry['italics'] !== [];
        $weights = $italic ? $entry['italics'] : ($entry['weights'] ?: $entry['italics']);
        if ($weights === []) {
            return [400, false];
        }
        usort($weights, fn ($a, $b) => abs($a - $weight) <=> abs($b - $weight) ?: $b <=> $a);

        return [$weights[0], $italic];
    }

    /**
     * Most used families of a category that have Latin letters.
     *
     * @return list<string>
     */
    public static function popular(string $category, int $limit): array
    {
        $list = array_filter(self::catalog(), fn ($e) => $e['category'] === $category && $e['latin']);
        uasort($list, fn ($a, $b) => $a['rank'] <=> $b['rank']);

        return array_slice(array_column($list, 'family'), 0, $limit);
    }

    public static function label(string $family, int $weight, bool $italic): string
    {
        $style = self::WEIGHTS[$weight] ?? (string) $weight;
        if ($italic) {
            $style = $style === 'Regular' ? 'Italic' : "{$style} Italic";
        }

        return $style === 'Regular' ? $family : "{$family} {$style}";
    }

    /** Local copy of one style (downloaded when missing). Null when it cannot be had. */
    public static function file(string $family, int $weight, bool $italic): ?string
    {
        $paths = self::files([[$family, $weight, $italic]]);

        return $paths[self::id($family, $weight, $italic)] ?? null;
    }

    /**
     * Local copies of several styles at once; missing ones are downloaded side by side.
     *
     * @param  list<array{0: string, 1: int, 2: bool}>  $styles  [family, weight, italic]
     * @return array<string, string> style id => file path (styles that failed are left out)
     */
    public static function files(array $styles): array
    {
        $paths = [];
        $missing = [];
        foreach ($styles as [$family, $weight, $italic]) {
            $entry = self::find($family);
            if ($entry === null) {
                continue;
            }
            [$weight, $italic] = self::nearest($entry, $weight, $italic);
            $id = self::id($entry['family'], $weight, $italic);
            $path = self::cachePath($id);
            if (is_file($path)) {
                $paths[$id] = $path;
            } elseif (self::enabled() && ! Cache::has("gfont-miss:{$id}")) {
                $missing[$id] = [$entry['family'], $weight, $italic];
            }
        }

        foreach (array_chunk($missing, 8, true) as $chunk) {
            $paths += self::download($chunk);
        }

        return $paths;
    }

    /** The library font (Asset) for one style, made from the cached file the first time. */
    public static function asset(string $family, int $weight, bool $italic): ?Asset
    {
        $entry = self::find($family);
        if ($entry === null) {
            return null;
        }
        [$weight, $italic] = self::nearest($entry, $weight, $italic);
        $source = 'google:'.$entry['family'].':'.$weight.':'.(int) $italic;

        $asset = Asset::where('kind', 'font')->where('source', $source)->first();
        if ($asset && is_file($asset->absolutePath())) {
            return $asset;
        }

        $path = self::file($entry['family'], $weight, $italic);
        if ($path === null) {
            return null;
        }

        $asset?->delete();
        $asset = AssetFiles::store($path, Str::slug($entry['family']).'.ttf', self::label($entry['family'], $weight, $italic));
        $asset->update(['source' => $source]);

        return $asset;
    }

    /**
     * The shipped catalogue made from Google's public font list (fonts.google.com/metadata/fonts):
     * [family, category letter, weights, italic weights, popularity rank, has Latin letters].
     */
    public static function buildCatalog(array $metadata): array
    {
        $letters = ['Sans Serif' => 's', 'Serif' => 'r', 'Display' => 'd', 'Handwriting' => 'h', 'Monospace' => 'm'];
        $families = [];
        foreach ((array) ($metadata['familyMetadataList'] ?? []) as $f) {
            if (! is_array($f) || ! is_string($f['family'] ?? null) || ! preg_match('/^[A-Za-z0-9 .\'&+-]{1,80}$/', $f['family'])) {
                continue;
            }
            $weights = $italics = [];
            foreach (array_keys((array) ($f['fonts'] ?? [])) as $style) {
                if (preg_match('/^([1-9]00)(i?)$/', (string) $style, $m)) {
                    $m[2] === 'i' ? $italics[] = (int) $m[1] : $weights[] = (int) $m[1];
                }
            }
            if ($weights === [] && $italics === []) {
                continue;
            }
            sort($weights);
            sort($italics);
            $families[] = [
                $f['family'],
                $letters[$f['category'] ?? ''] ?? 's',
                $weights,
                $italics,
                (int) ($f['popularity'] ?? 9999),
                in_array('latin', (array) ($f['subsets'] ?? []), true) ? 1 : 0,
            ];
        }
        usort($families, fn ($a, $b) => $a[4] <=> $b[4] ?: strcmp($a[0], $b[0]));

        return ['source' => 'fonts.google.com', 'updated' => date('Y-m-d'), 'families' => $families];
    }

    /** "Open Sans" 700 italic → "open-sans-700i" */
    public static function id(string $family, int $weight, bool $italic): string
    {
        return Str::slug($family).'-'.$weight.($italic ? 'i' : '');
    }

    public static function cachePath(string $id): string
    {
        return storage_path("app/font-cache/{$id}.ttf");
    }

    public static function norm(string $name): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]+/', '', $name) ?? '');
    }

    /**
     * @param  array<string, array{0: string, 1: int, 2: bool}>  $styles
     * @return array<string, string>
     */
    private static function download(array $styles): array
    {
        $dir = dirname(self::cachePath('x'));
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            Log::warning('Google Fonts: cannot create the font cache folder', ['dir' => $dir]);

            return [];
        }

        // 1. The stylesheet names the TTF file (an old browser name makes Google send TTF, not WOFF2)
        try {
            $sheets = Http::pool(fn (Pool $pool) => array_map(
                fn ($id) => $pool->as($id)->withHeaders(['User-Agent' => 'Mozilla/4.0'])->timeout(20)->connectTimeout(8)
                    ->get('https://fonts.googleapis.com/css2', ['family' => self::cssFamily(...$styles[$id])]),
                array_keys($styles),
            ));
        } catch (Throwable $e) {
            Log::warning('Google Fonts: stylesheet request failed', ['error' => $e->getMessage()]);

            return [];
        }

        $urls = [];
        foreach ($styles as $id => $style) {
            $response = $sheets[$id] ?? null;
            $css = $response instanceof \Illuminate\Http\Client\Response && $response->successful() ? $response->body() : '';
            if (preg_match('~url\((https://fonts\.gstatic\.com/[A-Za-z0-9/_.\-]+\.ttf)\)~', $css, $m)) {
                $urls[$id] = $m[1];
            } else {
                self::miss($id, 'no TTF in the stylesheet');
            }
        }
        if ($urls === []) {
            return [];
        }

        // 2. The font files
        try {
            $files = Http::pool(fn (Pool $pool) => array_map(
                fn ($id) => $pool->as($id)->timeout(30)->connectTimeout(8)->get($urls[$id]),
                array_keys($urls),
            ));
        } catch (Throwable $e) {
            Log::warning('Google Fonts: download failed', ['error' => $e->getMessage()]);

            return [];
        }

        $paths = [];
        foreach ($urls as $id => $url) {
            $response = $files[$id] ?? null;
            $body = $response instanceof \Illuminate\Http\Client\Response && $response->successful() ? $response->body() : '';
            if ($body === '' || strlen($body) > self::MAX_BYTES || ! in_array(substr($body, 0, 4), ["\x00\x01\x00\x00", 'OTTO', 'true'], true)) {
                self::miss($id, 'not a font file');

                continue;
            }
            $path = self::cachePath($id);
            $tmp = $path.'.'.Str::random(6).'.part';
            if (@file_put_contents($tmp, $body) === false) {
                self::miss($id, 'cannot write the cache');

                continue;
            }
            if (@imagettfbbox(12, 0, $tmp, 'Ab') === false || ! @rename($tmp, $path)) {
                @unlink($tmp);
                self::miss($id, 'font cannot be read');

                continue;
            }
            $paths[$id] = $path;
        }

        return $paths;
    }

    /** css2 family parameter: "Open Sans:ital,wght@1,700" */
    private static function cssFamily(string $family, int $weight, bool $italic): string
    {
        return $family.':ital,wght@'.(int) $italic.','.$weight;
    }

    /** Remember a failed style for a while so every import does not try it again. */
    private static function miss(string $id, string $why): void
    {
        Cache::put("gfont-miss:{$id}", true, now()->addHours(6));
        Log::info('Google Fonts: style not available', ['style' => $id, 'reason' => $why]);
    }
}
