<?php

namespace App\Services;

use App\Http\Controllers\Admin\CategoryController;
use App\Models\Asset;
use App\Models\Category;
use App\Models\Template;
use App\Rendering\DesignSanitizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Template export / import ("Deep Shot package").
 *
 * A package is a .zip with:
 *   deepshot.json   templates (with variants, inputs and layers), categories, file list
 *   assets/…        the images, fonts and videos the templates use
 *
 * Importing never trusts the package: every file is checked like a normal upload, every
 * design goes through DesignSanitizer, asset ids are re-mapped and templates arrive as drafts.
 * A .json file (no assets) can also be imported; image/font references are then dropped.
 */
class TemplatePackage
{
    public const FORMAT = 'deepshot-templates';

    public const VERSION = 1;

    private const MAX_ENTRIES = 3000;

    private const MAX_MANIFEST = 20 * 1024 * 1024;

    private const MAX_TOTAL = 1024 * 1024 * 1024;

    /* ---------------------------------------------------------------------
     | Export
     * ------------------------------------------------------------------- */

    /** @param  Collection<int, Template>  $roots  main templates (their variants come along) */
    public static function manifest(Collection $roots): array
    {
        $assetIds = [];
        $categories = [];
        $templates = [];

        foreach ($roots as $root) {
            $root->loadMissing(['category', 'variants']);
            $entry = self::templateData($root) + ['category' => $root->category?->slug, 'variants' => []];

            foreach ($root->variants as $variant) {
                $entry['variants'][] = self::templateData($variant);
            }

            foreach ([$root, ...$root->variants] as $t) {
                $assetIds = array_merge($assetIds, self::assetIds($t->layers ?? []));
            }

            if ($root->category) {
                $categories[$root->category->slug] = $root->category->only(['slug', 'name', 'icon', 'tone']);
            }
            $templates[] = $entry;
        }

        $assets = Asset::whereIn('id', array_unique($assetIds))->get()
            ->map(fn (Asset $a) => [
                'id' => $a->id,
                'kind' => $a->kind,
                'name' => $a->name,
                'file' => "assets/{$a->id}.".(pathinfo($a->path, PATHINFO_EXTENSION) ?: 'bin'),
            ])->values()->all();

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => now()->toIso8601String(),
            'app' => config('app.name'),
            'categories' => array_values($categories),
            'assets' => $assets,
            'templates' => $templates,
        ];
    }

    /** Build the .zip; returns the path of a temporary file. */
    public static function zip(Collection $roots): string
    {
        $manifest = self::manifest($roots);
        $tmp = tempnam(sys_get_temp_dir(), 'dsx');

        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);

        foreach ($manifest['assets'] as $item) {
            $path = Asset::find($item['id'])?->absolutePath();
            if ($path && is_file($path)) {
                $zip->addFile($path, $item['file']);
                $zip->setCompressionName($item['file'], $item['kind'] === 'font' ? ZipArchive::CM_DEFLATE : ZipArchive::CM_STORE);
            }
        }

        $zip->addFromString('deepshot.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->addFromString('README.txt', "Deep Shot template package.\nImport it in Admin → Templates → Import. Templates arrive as drafts.\n");
        $zip->close();

        return $tmp;
    }

    private static function templateData(Template $t): array
    {
        return [
            'name' => $t->name,
            'description' => $t->description,
            'status' => $t->status,
            'width' => $t->width,
            'height' => $t->height,
            'background' => $t->background,
            'fields' => $t->fields ?? [],
            'layers' => $t->layers ?? [],
        ];
    }

    /** @return list<int> asset ids a set of layers uses (images, video files and frames, fonts) */
    private static function assetIds(array $layers): array
    {
        $ids = [];
        foreach ($layers as $layer) {
            foreach (['asset', 'poster'] as $key) {
                if (isset($layer[$key]) && ctype_digit((string) $layer[$key])) {
                    $ids[] = (int) $layer[$key];
                }
            }
            if (preg_match('/^asset:(\d+)$/', (string) ($layer['font'] ?? ''), $m)) {
                $ids[] = (int) $m[1];
            }
        }

        return $ids;
    }

    /* ---------------------------------------------------------------------
     | Import
     * ------------------------------------------------------------------- */

    /** The largest file PHP accepts here (upload_max_filesize / post_max_size). */
    public static function maxUploadBytes(): int
    {
        $bytes = fn (string $v) => (int) $v * match (strtolower(substr(trim($v), -1))) { 'g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10, default => 1 };

        return max(1 << 20, min($bytes((string) ini_get('upload_max_filesize')), $bytes((string) ini_get('post_max_size'))));
    }

    public static function maxUploadLabel(): string
    {
        return round(self::maxUploadBytes() / (1 << 20)).' MB';
    }

    /**
     * @param  string  $file  uploaded .zip or .json
     * @return array{templates: int, variants: int, assets: int, first: ?Template}
     */
    public static function import(string $file): array
    {
        $created = [];

        try {
            $zip = new ZipArchive;
            $isZip = $zip->open($file, ZipArchive::RDONLY) === true;
            $manifest = self::readManifest($isZip ? $zip : null, $file);

            // 1. Files: each one is checked exactly like an upload
            $map = [];
            if ($isZip) {
                foreach (array_slice((array) ($manifest['assets'] ?? []), 0, 1000) as $item) {
                    $asset = self::importAsset($zip, (array) $item);
                    if ($asset) {
                        $created[] = $asset;
                        $map[(string) (int) ($item['id'] ?? 0)] = (string) $asset->id;
                    }
                }
                $zip->close();
            }

            // 2. Categories (matched by slug) and templates (always drafts)
            $result = DB::transaction(function () use ($manifest, $map) {
                $categories = self::importCategories((array) ($manifest['categories'] ?? []));
                $count = ['templates' => 0, 'variants' => 0, 'first' => null];

                foreach (array_slice((array) ($manifest['templates'] ?? []), 0, 500) as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $root = self::createTemplate($entry, $map, null, $categories[$entry['category'] ?? ''] ?? null);
                    $count['templates']++;
                    $count['first'] ??= $root;

                    foreach (array_slice((array) ($entry['variants'] ?? []), 0, 100) as $i => $variant) {
                        if (is_array($variant)) {
                            self::createTemplate($variant, $map, $root, $root->category_id, $i + 1);
                            $count['variants']++;
                        }
                    }
                }

                return $count;
            });

            if ($result['templates'] === 0) {
                self::fail('This package has no templates.');
            }

            return $result + ['assets' => count($created)];
        } catch (\Throwable $e) {
            // Nothing half-imported: remove the files saved so far
            foreach ($created as $asset) {
                Storage::disk('local')->delete($asset->path);
                $asset->delete();
            }
            throw $e;
        }
    }

    private static function readManifest(?ZipArchive $zip, string $file): array
    {
        if ($zip) {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                self::fail('This package has too many files.');
            }
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $total += (int) ($zip->statIndex($i)['size'] ?? 0);
            }
            $stat = $zip->statName('deepshot.json');
            if (! $stat || $total > self::MAX_TOTAL || $stat['size'] > self::MAX_MANIFEST) {
                self::fail('This is not a Deep Shot template package (deepshot.json is missing or too large).');
            }
            $json = (string) $zip->getFromName('deepshot.json');
        } else {
            if (filesize($file) > self::MAX_MANIFEST) {
                self::fail('This file is too large.');
            }
            $json = (string) file_get_contents($file);
        }

        $manifest = json_decode($json, true);
        if (! is_array($manifest) || ($manifest['format'] ?? '') !== self::FORMAT) {
            self::fail('This is not a Deep Shot template file. Use a .zip or .json exported from Deep Shot.');
        }
        if ((int) ($manifest['version'] ?? 0) > self::VERSION) {
            self::fail('This package was made by a newer version of Deep Shot.');
        }

        return $manifest;
    }

    private static function importAsset(ZipArchive $zip, array $item): ?Asset
    {
        $name = (string) ($item['file'] ?? '');
        if (! preg_match('#^assets/\d{1,10}\.[a-z0-9]{2,4}$#', $name)) {
            return null; // only plain names inside assets/ (no paths, no tricks)
        }

        $stat = $zip->statName($name);
        if (! $stat || $stat['size'] <= 0 || $stat['size'] > AssetFiles::MAX_BYTES) {
            return null;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'dsa');
        try {
            $in = $zip->getStream($name);
            $out = fopen($tmp, 'wb');
            $copied = $in && $out ? stream_copy_to_stream($in, $out, AssetFiles::MAX_BYTES + 1) : 0;
            $in && fclose($in);
            $out && fclose($out);

            if ($copied <= 0 || $copied > AssetFiles::MAX_BYTES) {
                return null;
            }

            try {
                return AssetFiles::store($tmp, basename($name), (string) ($item['name'] ?? ''));
            } catch (ValidationException) {
                return null; // a broken or unsupported file is skipped, the rest still imports
            }
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array<string, int> category id by slug */
    private static function importCategories(array $items): array
    {
        $ids = [];
        foreach (array_slice($items, 0, 200) as $item) {
            $slug = is_array($item) ? (string) ($item['slug'] ?? '') : '';
            if (! preg_match('/^[a-z0-9-]{1,60}$/', $slug)) {
                continue;
            }
            $category = Category::firstOrCreate(['slug' => $slug], [
                'name' => mb_substr(trim(strip_tags((string) ($item['name'] ?? ''))), 0, 60) ?: ucfirst($slug),
                'icon' => in_array($item['icon'] ?? '', CategoryController::ICONS, true) ? $item['icon'] : CategoryController::ICONS[0],
                'tone' => in_array($item['tone'] ?? '', CategoryController::TONES, true) ? $item['tone'] : 'violet',
                'sort' => (int) Category::max('sort') + 1,
                'is_active' => true,
            ]);
            $ids[$slug] = $category->id;
        }

        return $ids;
    }

    private static function createTemplate(array $entry, array $map, ?Template $parent, ?int $categoryId, int $sort = 0): Template
    {
        $design = DesignSanitizer::clean([
            'width' => $entry['width'] ?? 1080,
            'height' => $entry['height'] ?? 1080,
            'background' => $entry['background'] ?? '#ffffff',
            'fields' => $entry['fields'] ?? [],
            'layers' => self::remap((array) ($entry['layers'] ?? []), $map),
        ]);

        $name = mb_substr(trim(strip_tags((string) ($entry['name'] ?? ''))), 0, 120) ?: 'Imported template';

        return Template::create([
            'parent_id' => $parent?->id,
            'category_id' => $categoryId,
            'name' => $name,
            'slug' => Template::uniqueSlug($name),
            'description' => mb_substr(trim(strip_tags((string) ($entry['description'] ?? ''))), 0, 255) ?: null,
            'width' => $design['width'],
            'height' => $design['height'],
            'background' => $design['background'],
            'fields' => $design['fields'],
            'layers' => $design['layers'],
            'status' => 'draft',
            'sort' => $sort,
        ]);
    }

    /** Point layers at the newly imported files; references to files we do not have are cleared. */
    private static function remap(array $layers, array $map): array
    {
        foreach ($layers as $i => $layer) {
            if (! is_array($layer)) {
                continue;
            }
            foreach (['asset', 'poster'] as $key) {
                if (isset($layer[$key]) && ctype_digit((string) $layer[$key])) {
                    $layers[$i][$key] = $map[(string) (int) $layer[$key]] ?? '';
                }
            }
            if (preg_match('/^asset:(\d+)$/', (string) ($layer['font'] ?? ''), $m)) {
                $layers[$i]['font'] = isset($map[$m[1]]) ? 'asset:'.$map[$m[1]] : 'sans';
            }
        }

        return $layers;
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['package' => $message]);
    }
}
