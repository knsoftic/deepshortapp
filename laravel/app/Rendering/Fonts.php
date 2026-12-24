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

    /** @return list<array{key: string, label: string}> */
    public static function options(): array
    {
        $options = [];

        foreach (self::BUILT_IN as $key => $label) {
            $options[] = ['key' => $key, 'label' => $label];
        }

        foreach (Asset::where('kind', 'font')->orderBy('name')->get() as $font) {
            $options[] = ['key' => $font->fontKey(), 'label' => $font->name];
        }

        return $options;
    }
}
