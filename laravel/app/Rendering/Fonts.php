<?php

namespace App\Rendering;

use App\Models\Asset;

/** Resolves font keys used in layers ("sans-bold", "asset:12") to TTF/OTF files. */
class Fonts
{
    public const BUILT_IN = [
        'sans' => 'Sans',
        'sans-bold' => 'Sans Bold',
        'sans-italic' => 'Sans Italic',
        'sans-bold-italic' => 'Sans Bold Italic',
        'serif' => 'Serif',
        'serif-bold' => 'Serif Bold',
        'mono' => 'Mono',
        'mono-bold' => 'Mono Bold',
    ];

    /** @var array<string, string> */
    private static array $resolved = [];

    public static function path(string $key): string
    {
        if (isset(self::$resolved[$key])) {
            return self::$resolved[$key];
        }

        $path = null;

        if (str_starts_with($key, 'asset:')) {
            $asset = Asset::where('kind', 'font')->find((int) substr($key, 6));
            $path = $asset && is_file($asset->absolutePath()) ? $asset->absolutePath() : null;
        }

        $path ??= resource_path('fonts/'.(array_key_exists($key, self::BUILT_IN) ? $key : 'sans').'.ttf');

        return self::$resolved[$key] = $path;
    }

    /** Family, weight and italic of the built-in fonts (so the editor can switch Bold / Italic). */
    public const BUILT_IN_STYLES = [
        'sans' => ['Sans', 400, false], 'sans-bold' => ['Sans', 700, false],
        'sans-italic' => ['Sans', 400, true], 'sans-bold-italic' => ['Sans', 700, true],
        'serif' => ['Serif', 400, false], 'serif-bold' => ['Serif', 700, false],
        'mono' => ['Mono', 400, false], 'mono-bold' => ['Mono', 700, false],
    ];

    /**
     * Every font of the site with its family, weight and italic. Google fonts know their
     * family from where they came from; uploaded ones from the style words in their name.
     *
     * @return list<array{key: string, label: string, family: string, weight: int, italic: bool, google: bool}>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::BUILT_IN as $key => $label) {
            [$family, $weight, $italic] = self::BUILT_IN_STYLES[$key];
            $options[] = ['key' => $key, 'label' => $label, 'family' => $family, 'weight' => $weight, 'italic' => $italic, 'google' => false];
        }

        foreach (Asset::where('kind', 'font')->orderBy('name')->get() as $font) {
            if (preg_match('/^google:(.+):([1-9]00):([01])$/', (string) $font->source, $m)) {
                [$family, $weight, $italic, $google] = [$m[1], (int) $m[2], $m[3] === '1', true];
            } else {
                [$family, $weight, $italic] = GoogleFonts::splitStyle((string) $font->name);
                $google = false;
            }
            $options[] = ['key' => $font->fontKey(), 'label' => $font->name, 'family' => $family, 'weight' => $weight, 'italic' => $italic, 'google' => $google];
        }

        return $options;
    }
}
