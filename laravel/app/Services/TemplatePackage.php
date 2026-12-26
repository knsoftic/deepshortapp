<?php

namespace App\Services;

use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\TemplateController;
use App\Models\Asset;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Template;
use App\Models\TemplateVersion;
use App\Models\User;
use App\Rendering\DesignSanitizer;
use App\Rendering\Fonts;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Template export / import ("Deep Shot package").
 *
 * A package is a .zip with:
 *   deepshot.json   every database value of the templates: variants, inputs, layers, size,
 *                   background, status, order, link name (slug), category, plan access and
 *                   save history; plus the categories, the file list and (full exports) the
 *                   brand colours and brand fonts
 *   assets/…        the images, fonts and videos those designs use
 *
 * It is not an SQL dump on purpose: SQL from a file could change anything in the database.
 * Importing never trusts the package: every file is checked like a normal upload, every
 * design goes through DesignSanitizer, ids are re-mapped, and files the site already has
 * are reused instead of being saved twice. A .json file (no files) can also be imported.
 */
class TemplatePackage
{
    public const FORMAT = 'deepshot-templates';

    public const VERSION = 2;

    /** Save-history entries exported per template (newest first). */
    public const HISTORY = 30;

    public const STATUS_MODES = ['draft', 'keep'];

    public const EXISTING_MODES = ['copy', 'replace', 'skip'];

    private const MAX_ENTRIES = 3000;

    private const MAX_MANIFEST = 30 * 1024 * 1024;

    private const MAX_TOTAL = 1024 * 1024 * 1024;

    /* ---------------------------------------------------------------------
     | Export
     * ------------------------------------------------------------------- */

    /**
     * @param  Collection<int, Template>  $roots  main templates (their variants come along)
     * @param  bool  $brand  include the brand colours and brand fonts (full exports)
     */
    public static function manifest(Collection $roots, bool $brand = false): array
    {
        $assetIds = [];
        $categories = [];
        $templates = [];
        $counts = ['templates' => 0, 'variants' => 0, 'history' => 0];

        foreach ($roots as $root) {
            $root->loadMissing(['category', 'variants', 'plans']);
            $entry = self::templateData($root) + [
                'category' => $root->category?->slug,
                'plans' => $root->plans->map(fn (Plan $p) => ['slug' => $p->slug, 'name' => $p->name])->values()->all(),
                'variants' => [],
            ];

            foreach ($root->variants as $variant) {
                $entry['variants'][] = self::templateData($variant);
            }

            foreach ([$entry, ...$entry['variants']] as $data) {
                $assetIds = array_merge($assetIds, self::assetIds($data['layers']));
                foreach ($data['history'] as $old) {
                    $assetIds = array_merge($assetIds, self::assetIds($old['design']['layers'] ?? []));
                }
                $counts['history'] += count($data['history']);
            }

            if ($root->category) {
                $categories[$root->category->slug] = $root->category->only(['slug', 'name', 'subtitle', 'icon', 'tone', 'sort', 'is_active']);
            }
            $templates[] = $entry;
            $counts['templates']++;
            $counts['variants'] += count($entry['variants']);
        }

        $brandData = null;
        if ($brand) {
            $brandData = ['palette' => TemplateController::palette(), 'fonts' => TemplateController::brandFonts()];
            foreach ($brandData['fonts'] as $key) {
                if (preg_match('/^asset:(\d+)$/', $key, $m)) {
                    $assetIds[] = (int) $m[1];
                }
            }
        }

        $assets = Asset::whereIn('id', array_unique($assetIds))->orderBy('id')->get()
            ->map(fn (Asset $a) => [
                'id' => $a->id,
                'kind' => $a->kind,
                'name' => $a->name,
                'size' => $a->size,
                'source' => $a->source,
                'file' => "assets/{$a->id}.".(pathinfo($a->path, PATHINFO_EXTENSION) ?: 'bin'),
            ])->values()->all();

        return array_filter([
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => now()->toIso8601String(),
            'app' => config('app.name'),
            'counts' => $counts + ['files' => count($assets)],
            'categories' => array_values($categories),
            'brand' => $brandData,
            'assets' => $assets,
            'templates' => $templates,
        ], fn ($v) => $v !== null);
    }

    /** Build the .zip; returns the path of a temporary file. */
    public static function zip(Collection $roots, bool $brand = false): string
    {
        $manifest = self::manifest($roots, $brand);
        $tmp = tempnam(sys_get_temp_dir(), 'dsx');

        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);

        $paths = Asset::whereIn('id', array_column($manifest['assets'], 'id'))->get()->keyBy('id');
        foreach ($manifest['assets'] as $item) {
            $path = $paths[$item['id']]?->absolutePath();
            if ($path && is_file($path)) {
                $zip->addFile($path, $item['file']);
                $zip->setCompressionName($item['file'], $item['kind'] === 'font' ? ZipArchive::CM_DEFLATE : ZipArchive::CM_STORE);
            }
        }

        $c = $manifest['counts'];
        $zip->addFromString('deepshot.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->addFromString('README.txt', "Deep Shot template package\n"
            ."Exported: {$manifest['exported_at']}\n"
            ."Templates: {$c['templates']}, variants: {$c['variants']}, files: {$c['files']}, saved versions: {$c['history']}\n\n"
            ."deepshot.json holds every database value of these templates (design, inputs, layers, status,\n"
            ."order, category, plan access, save history). assets/ holds their images, fonts and videos.\n\n"
            ."Import it in Admin → Templates → Import.\n");
        $zip->close();

        return $tmp;
    }

    private static function templateData(Template $t): array
    {
        $history = $t->versions()->latest('id')->take(self::HISTORY)->get(['id', 'design', 'created_at'])
            ->map(fn (TemplateVersion $v) => ['at' => $v->created_at?->toIso8601String(), 'design' => $v->design])
            ->all();

        return [
            'name' => $t->name,
            'slug' => $t->slug,
            'description' => $t->description,
            'status' => $t->status,
            'sort' => (int) $t->sort,
            'width' => $t->width,
            'height' => $t->height,
            'background' => $t->background,
            'fields' => $t->fields ?? [],
            'layers' => $t->layers ?? [],
            'history' => $history,
        ];
    }

    /** @return list<int> asset ids a set of layers uses (images, video files and frames, fonts) */
    private static function assetIds(array $layers): array
    {
        $ids = [];
        foreach ($layers as $layer) {
            if (! is_array($layer)) {
                continue;
            }
            foreach (['asset', 'poster'] as $key) {
                if (isset($layer[$key]) && ctype_digit((string) $layer[$key])) {
                    $ids[] = (int) $layer[$key];
                }
            }
            if (preg_match('/^asset:(\d+)$/', (string) ($layer['font'] ?? ''), $m)) {
                $ids[] = (int) $m[1];
            }
            // Fonts of styled parts inside a text
            foreach ((array) ($layer['parts'] ?? []) as $part) {
                if (is_array($part) && preg_match('/^asset:(\d+)$/', (string) ($part['font'] ?? ''), $m)) {
                    $ids[] = (int) $m[1];
                }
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
     * @param  string  $status  draft = everything arrives as a draft; keep = Live stays Live
     * @param  string  $existing  when a main template with the same link name exists: copy (add a new one),
     *                            replace (update it; its old design stays in Version history) or skip
     * @param  string|null  $newName  typed on the Import form: the template is always added as a new one with this name
     *                                (with several templates in the file: "New name · their name"). Names already used are refused.
     *                                Without it, a name already used gets (2), (3)… so no two templates share a name.
     * @return array{templates: int, replaced: int, skipped: int, variants: int, assets: int, reused: int, history: int, brand: bool, first: ?Template}
     */
    public static function import(string $file, string $status = 'draft', string $existing = 'copy', ?User $by = null, ?string $newName = null): array
    {
        $newName = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $newName))), 0, 120);
        $status = in_array($status, self::STATUS_MODES, true) ? $status : 'draft';
        $existing = in_array($existing, self::EXISTING_MODES, true) ? $existing : 'copy';
        $created = [];

        try {
            $zip = new ZipArchive;
            $isZip = $zip->open($file, ZipArchive::RDONLY) === true;
            $manifest = self::readManifest($isZip ? $zip : null, $file);

            // 1. Files: each one is checked exactly like an upload; files we already have are reused
            $map = [];
            $reused = 0;
            if ($isZip) {
                foreach (array_slice((array) ($manifest['assets'] ?? []), 0, 1500) as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    [$asset, $isNew] = self::importAsset($zip, $item);
                    if ($asset) {
                        $isNew ? $created[] = $asset : $reused++;
                        $map[(string) (int) ($item['id'] ?? 0)] = (string) $asset->id;
                    }
                }
                $zip->close();
            }

            // 2. Categories (matched by link name), plans (matched, never created) and templates
            $result = DB::transaction(function () use ($manifest, $map, $status, $existing, $by, $newName) {
                $categories = self::importCategories((array) ($manifest['categories'] ?? []));
                $plans = Plan::pluck('id', 'slug')->all();
                $count = ['templates' => 0, 'replaced' => 0, 'skipped' => 0, 'variants' => 0, 'history' => 0, 'first' => null];

                $entries = array_values(array_filter(array_slice((array) ($manifest['templates'] ?? []), 0, 500), 'is_array'));
                foreach ($entries as $entry) {
                    $categoryId = $categories[$entry['category'] ?? ''] ?? null;
                    $slug = self::validSlug($entry['slug'] ?? null);
                    // A typed name always means "add it as a new template"
                    $current = $slug && $newName === '' ? Template::main()->where('slug', $slug)->first() : null;
                    if ($newName !== '') {
                        $name = count($entries) === 1 ? $newName : mb_substr($newName.' · '.self::texts($entry)['name'], 0, 120);
                        if (Template::nameTaken($name)) {
                            self::fail("A template named “{$name}” is already here. Type a different name.");
                        }
                    } else {
                        $name = Template::uniqueName(self::texts($entry)['name']);
                    }

                    if ($current && $existing === 'skip') {
                        $count['skipped']++;

                        continue;
                    }

                    if ($current && $existing === 'replace') {
                        $root = self::replaceTemplate($current, $entry, $map, $status, $categoryId, $by);
                        $count['replaced']++;
                    } else {
                        $root = self::createTemplate($entry, $map, null, $categoryId, $status, (int) ($entry['sort'] ?? 0), $name);
                        $count['history'] += self::importHistory($root, $entry, $map);
                        $count['templates']++;
                    }
                    $count['first'] ??= $root;
                    self::linkPlans($root, (array) ($entry['plans'] ?? []), $plans, isset($entry['plans']));

                    foreach (array_slice((array) ($entry['variants'] ?? []), 0, 100) as $i => $variantEntry) {
                        if (! is_array($variantEntry)) {
                            continue;
                        }
                        $variantSlug = self::validSlug($variantEntry['slug'] ?? null);
                        $match = $current && $existing === 'replace' && $variantSlug
                            ? $root->variants()->where('slug', $variantSlug)->first()
                            : null;

                        if ($match) {
                            self::replaceTemplate($match, $variantEntry, $map, $status, $root->category_id, $by);
                        } else {
                            $variant = self::createTemplate($variantEntry, $map, $root, $root->category_id, $status, (int) ($variantEntry['sort'] ?? $i + 1));
                            $count['history'] += self::importHistory($variant, $variantEntry, $map);
                        }
                        $count['variants']++;
                    }
                }

                return $count;
            });

            if ($result['templates'] + $result['replaced'] + $result['skipped'] === 0) {
                self::fail('This package has no templates.');
            }

            $brand = self::importBrand((array) ($manifest['brand'] ?? []), $map);

            return $result + ['assets' => count($created), 'reused' => $reused, 'brand' => $brand];
        } catch (\Throwable $e) {
            // Nothing half-imported: remove the files saved so far (reused files are untouched)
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
                $entry = $zip->statIndex($i);
                $total += (int) ($entry['size'] ?? 0);
                // A real export only has plain names; anything that could point outside a folder is refused
                $name = (string) ($entry['name'] ?? '');
                if ($name === '' || str_contains($name, '..') || str_contains($name, '\\') || str_contains($name, ':') || str_starts_with($name, '/')) {
                    self::fail('This package has unsafe file names, so it was not imported.');
                }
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
            $json = @file_get_contents($file);
            if ($json === false) {
                self::fail('This file could not be read. Try exporting it again.');
            }
        }

        $manifest = json_decode($json, true, 64);
        if (! is_array($manifest) || ($manifest['format'] ?? '') !== self::FORMAT) {
            self::fail('This is not a Deep Shot template file. Use a .zip or .json exported from Deep Shot.');
        }
        if ((int) ($manifest['version'] ?? 0) > self::VERSION) {
            self::fail('This package was made by a newer version of Deep Shot. Update this site first.');
        }

        return $manifest;
    }

    /** @return array{0: ?Asset, 1: bool} the asset and whether it was newly saved */
    private static function importAsset(ZipArchive $zip, array $item): array
    {
        $name = (string) ($item['file'] ?? '');
        if (! preg_match('#^assets/\d{1,10}\.[a-z0-9]{2,4}$#', $name)) {
            return [null, false]; // only plain names inside assets/ (no paths, no tricks)
        }

        $stat = $zip->statName($name);
        if (! $stat || $stat['size'] <= 0 || $stat['size'] > AssetFiles::MAX_BYTES) {
            return [null, false];
        }

        $tmp = tempnam(sys_get_temp_dir(), 'dsa');
        try {
            $in = $zip->getStream($name);
            $out = fopen($tmp, 'wb');
            $copied = $in && $out ? stream_copy_to_stream($in, $out, AssetFiles::MAX_BYTES + 1) : 0;
            $in && fclose($in);
            $out && fclose($out);

            if ($copied <= 0 || $copied > AssetFiles::MAX_BYTES) {
                return [null, false];
            }

            // The same file is already on this site (an earlier import, or the same site): reuse it
            $hash = sha1_file($tmp);
            foreach (Asset::where('size', $copied)->get() as $known) {
                $path = $known->absolutePath();
                if ($path && is_file($path) && sha1_file($path) === $hash) {
                    return [$known, false];
                }
            }

            try {
                $asset = AssetFiles::store($tmp, basename($name), (string) ($item['name'] ?? ''));
                // A Google font keeps its family / weight / italic, so the editor groups it and it is not downloaded twice
                $source = (string) ($item['source'] ?? '');
                if ($asset->isFont() && preg_match('/^google:[A-Za-z0-9 .\'&+-]{1,80}:[1-9]00:[01]$/', $source) && ! Asset::where('source', $source)->exists()) {
                    $asset->update(['source' => $source]);
                }

                return [$asset, true];
            } catch (ValidationException) {
                return [null, false]; // a broken or unsupported file is skipped, the rest still imports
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
                'subtitle' => mb_substr(trim(strip_tags((string) ($item['subtitle'] ?? ''))), 0, 80) ?: null,
                'icon' => in_array($item['icon'] ?? '', CategoryController::ICONS, true) ? $item['icon'] : CategoryController::ICONS[0],
                'tone' => in_array($item['tone'] ?? '', CategoryController::TONES, true) ? $item['tone'] : 'violet',
                'sort' => isset($item['sort']) && is_numeric($item['sort']) ? max(0, min(100000, (int) $item['sort'])) : (int) Category::max('sort') + 1,
                'is_active' => ! array_key_exists('is_active', $item) || filter_var($item['is_active'], FILTER_VALIDATE_BOOLEAN),
            ]);
            $ids[$slug] = $category->id;
        }

        return $ids;
    }

    private static function design(array $entry, array $map): array
    {
        return DesignSanitizer::clean([
            'width' => $entry['width'] ?? 1080,
            'height' => $entry['height'] ?? 1080,
            'background' => $entry['background'] ?? '#ffffff',
            'fields' => $entry['fields'] ?? [],
            'layers' => self::remap((array) ($entry['layers'] ?? []), $map),
        ]);
    }

    /** @return array{name: string, description: ?string} */
    private static function texts(array $entry): array
    {
        return [
            'name' => mb_substr(trim(strip_tags((string) ($entry['name'] ?? ''))), 0, 120) ?: 'Imported template',
            'description' => mb_substr(trim(strip_tags((string) ($entry['description'] ?? ''))), 0, 255) ?: null,
        ];
    }

    private static function statusFor(array $entry, string $mode): string
    {
        return $mode === 'keep' && ($entry['status'] ?? '') === 'published' ? 'published' : 'draft';
    }

    private static function createTemplate(array $entry, array $map, ?Template $parent, ?int $categoryId, string $status, int $sort, ?string $name = null): Template
    {
        $design = self::design($entry, $map);
        $texts = self::texts($entry);
        // A new name gets its own link name; otherwise the file's link name is kept when it is free
        $slug = $name === null || $name === $texts['name'] ? self::validSlug($entry['slug'] ?? null) : null;
        $texts['name'] = $name ?? $texts['name'];

        return Template::create([
            'parent_id' => $parent?->id,
            'category_id' => $categoryId,
            'name' => $texts['name'],
            'slug' => $slug && ! Template::where('slug', $slug)->exists() ? $slug : Template::uniqueSlug($texts['name']),
            'description' => $texts['description'],
            'width' => $design['width'],
            'height' => $design['height'],
            'background' => $design['background'],
            'fields' => $design['fields'],
            'layers' => $design['layers'],
            'status' => self::statusFor($entry, $status),
            'sort' => max(0, min(100000, $sort)),
        ]);
    }

    /** Update a template in place; its current design is kept in Version history first. */
    private static function replaceTemplate(Template $template, array $entry, array $map, string $status, ?int $categoryId, ?User $by): Template
    {
        $template->snapshot($by);
        $design = self::design($entry, $map);
        $texts = self::texts($entry);

        $template->update([
            'category_id' => $categoryId ?? $template->category_id,
            // never give it a name another main template already uses
            'name' => ! $template->parent_id && Template::nameTaken($texts['name'], $template->id) ? $template->name : $texts['name'],
            'description' => $texts['description'],
            'width' => $design['width'],
            'height' => $design['height'],
            'background' => $design['background'],
            'fields' => $design['fields'],
            'layers' => $design['layers'],
            // "keep" copies Live/Draft from the file; "draft" leaves the current status alone
            'status' => $status === 'keep' ? self::statusFor($entry, 'keep') : $template->status,
        ]);
        $template->snapshot($by);

        return $template;
    }

    /** Old saves from the package go into the new template's Version history (oldest first). */
    private static function importHistory(Template $template, array $entry, array $map): int
    {
        $items = array_reverse(array_slice(array_values(array_filter((array) ($entry['history'] ?? []), 'is_array')), 0, TemplateVersion::KEEP));
        $count = 0;

        foreach ($items as $item) {
            if (! is_array($item['design'] ?? null)) {
                continue;
            }
            $design = self::design($item['design'], $map);
            try {
                $at = Carbon::parse((string) ($item['at'] ?? ''));
                $at = $at->isFuture() ? now() : $at;
            } catch (\Throwable) {
                $at = now();
            }
            $template->versions()->create(['hash' => sha1(json_encode($design)), 'design' => $design, 'created_at' => $at]);
            $count++;
        }

        return $count;
    }

    /**
     * Plan access by plan link name. Plans are never created by an import (prices stay the admin's call);
     * when none of the package's plans exist here, the template keeps this site's default (all paid plans).
     */
    private static function linkPlans(Template $root, array $items, array $plans, bool $given): void
    {
        if (! $given) {
            return;
        }
        $ids = [];
        foreach (array_slice($items, 0, 50) as $item) {
            $slug = is_array($item) ? (string) ($item['slug'] ?? '') : '';
            if (isset($plans[$slug])) {
                $ids[] = $plans[$slug];
            }
        }
        if ($ids) {
            $root->plans()->sync(array_unique($ids));
        }
    }

    /** Brand colours and brand fonts from a full export are added to this site's own (nothing is removed). */
    private static function importBrand(array $brand, array $map): bool
    {
        if (! $brand) {
            return false;
        }

        $colors = array_filter(array_map(
            fn ($c) => is_string($c) ? DesignSanitizer::color($c) : '',
            array_slice((array) ($brand['palette'] ?? []), 0, 40)
        ));
        $palette = array_slice(array_values(array_unique([...TemplateController::palette(), ...$colors])), 0, 40);

        $known = array_column(Fonts::options(), 'key');
        $fonts = [];
        foreach (array_slice((array) ($brand['fonts'] ?? []), 0, 12) as $key) {
            if (! is_string($key)) {
                continue;
            }
            if (preg_match('/^asset:(\d+)$/', $key, $m)) {
                $key = isset($map[$m[1]]) ? 'asset:'.$map[$m[1]] : '';
            }
            if (in_array($key, $known, true)) {
                $fonts[] = $key;
            }
        }
        $brandFonts = array_slice(array_values(array_unique([...TemplateController::brandFonts(), ...$fonts])), 0, 12);

        Settings::save(['editor.palette' => json_encode($palette), 'editor.brand_fonts' => json_encode($brandFonts)]);

        return true;
    }

    private static function validSlug(mixed $slug): ?string
    {
        return is_string($slug) && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) && strlen($slug) <= 120 ? $slug : null;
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
            foreach ((array) ($layer['parts'] ?? []) as $j => $part) {
                if (is_array($part) && preg_match('/^asset:(\d+)$/', (string) ($part['font'] ?? ''), $m)) {
                    $layers[$i]['parts'][$j]['font'] = isset($map[$m[1]]) ? 'asset:'.$map[$m[1]] : '';
                }
            }
        }

        return $layers;
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['package' => $message]);
    }
}
