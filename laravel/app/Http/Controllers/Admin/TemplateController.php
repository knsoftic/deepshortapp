<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Template;
use App\Rendering\DesignSanitizer;
use App\Models\TemplateVersion;
use App\Rendering\Fonts;
use App\Rendering\TemplateFields;
use App\Rendering\TemplateImages;
use App\Rendering\TemplateRenderer;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TemplateController extends Controller
{
    /** Ready canvas sizes (real screen pixels for phones and tablets). */
    public const SIZES = [
        ['group' => 'iPhone', 'label' => 'iPhone 16 Pro Max', 'w' => 1320, 'h' => 2868],
        ['group' => 'iPhone', 'label' => 'iPhone 16 Pro', 'w' => 1206, 'h' => 2622],
        ['group' => 'iPhone', 'label' => 'iPhone 16 / 15', 'w' => 1179, 'h' => 2556],
        ['group' => 'iPhone', 'label' => 'iPhone 13 / 14', 'w' => 1170, 'h' => 2532],
        ['group' => 'iPhone', 'label' => 'iPhone SE', 'w' => 750, 'h' => 1334],
        ['group' => 'Android', 'label' => 'Android (Pixel, most phones)', 'w' => 1080, 'h' => 2400],
        ['group' => 'Android', 'label' => 'Samsung Galaxy S', 'w' => 1080, 'h' => 2340],
        ['group' => 'Android', 'label' => 'Android large (QHD+)', 'w' => 1440, 'h' => 3120],
        ['group' => 'Android', 'label' => 'Android small', 'w' => 720, 'h' => 1600],
        ['group' => 'Tablet', 'label' => 'iPad 11"', 'w' => 1668, 'h' => 2388],
        ['group' => 'Tablet', 'label' => 'Android tablet', 'w' => 1600, 'h' => 2560],
        ['group' => 'Social & print', 'label' => 'Square post', 'w' => 1080, 'h' => 1080],
        ['group' => 'Social & print', 'label' => 'Portrait post', 'w' => 1080, 'h' => 1350],
        ['group' => 'Social & print', 'label' => 'Story / status', 'w' => 1080, 'h' => 1920],
        ['group' => 'Social & print', 'label' => 'Landscape / banner', 'w' => 1200, 'h' => 628],
        ['group' => 'Social & print', 'label' => 'Card (A5 ratio)', 'w' => 1240, 'h' => 1748],
    ];

    public function index(Request $request): View
    {
        $category = $request->query('category');
        $status = in_array($request->query('status'), ['draft', 'published'], true) ? $request->query('status') : null;
        $search = trim((string) $request->query('q', ''));

        $templates = Template::main()
            ->with(['category', 'variants'])
            ->when($category, fn ($q) => $q->whereHas('category', fn ($c) => $c->where('slug', $category)))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.addcslashes($search, '%_').'%'))
            ->orderBy('sort')
            ->latest('updated_at')
            ->paginate(24)
            ->withQueryString();

        return view('admin.templates.index', [
            'templates' => $templates,
            'categories' => Category::orderBy('sort')->get(),
            'category' => $category,
            'status' => $status,
            'search' => $search,
        ]);
    }

    public function create(): View
    {
        return view('admin.templates.create', [
            'categories' => Category::orderBy('sort')->get(),
            'sizes' => self::SIZES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', function ($attribute, $value, $fail) {
                if (Template::nameTaken((string) $value)) {
                    $fail('A template with this name is already here. Choose a different name.');
                }
            }],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'width' => ['required', 'integer', 'min:16', 'max:'.TemplateRenderer::MAX_SIDE],
            'height' => ['required', 'integer', 'min:16', 'max:'.TemplateRenderer::MAX_SIDE],
            'background' => ['nullable', 'string', 'max:9'],
        ]);

        $template = Template::create([
            'name' => $data['name'],
            'slug' => Template::uniqueSlug($data['name']),
            'category_id' => $data['category_id'] ?? null,
            'width' => $data['width'],
            'height' => $data['height'],
            'background' => DesignSanitizer::color($data['background'] ?? '') ?: '#ffffff',
            'layers' => [],
            'status' => 'draft',
        ]);

        return redirect()->route('admin.templates.edit', $template);
    }

    public function edit(Template $template): View
    {
        $root = $template->root();
        $family = collect([$root])->merge($root->variants()->get());

        return view('admin.templates.editor', [
            'template' => $template,
            'config' => [
                'template' => [
                    'id' => $template->id,
                    'slug' => $template->slug,
                    'name' => $template->name,
                    'description' => $template->description,
                    'category_id' => $template->category_id,
                    'status' => $template->status,
                    'isVariant' => $template->parent_id !== null,
                    'width' => $template->width,
                    'height' => $template->height,
                    'background' => $template->background,
                    'fields' => $template->fields ?? [],
                    'layers' => $template->layers ?? [],
                ],
                'family' => $family->map(fn (Template $t) => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'status' => $t->status,
                    'url' => route('admin.templates.edit', $t),
                    'current' => $t->is($template),
                ])->values(),
                'categories' => Category::orderBy('sort')->get(['id', 'name']),
                'sizes' => self::SIZES,
                'fonts' => Fonts::options(),
                'kit' => AssetController::kitIcons(),
                'inputTypes' => TemplateFields::TYPES,
                'dateFormats' => TemplateFields::formats('date'),
                'timeFormats' => TemplateFields::formats('time'),
                'letterCases' => TemplateFields::CASES,
                'maskChars' => TemplateFields::MASK_CHARS,
                'savedInputs' => self::savedInputs(),
                'phoneNetworks' => array_map(fn ($n) => ['label' => $n[0], 'range' => $n[2]], TemplateFields::NETWORKS),
                'phoneFormats' => TemplateFields::PHONE_FORMATS,
                'nameLists' => \App\Rendering\RandomNames::LISTS,
                'nameStyles' => \App\Rendering\RandomNames::STYLES,
                'palette' => self::palette(),
                'brandFonts' => self::brandFonts(),
                'urls' => [
                    'save' => route('admin.templates.update', $template),
                    'preview' => route('admin.templates.preview', $template),
                    'variant' => route('admin.templates.variant', $template),
                    'publish' => route('admin.templates.publish', $template),
                    'assets' => route('admin.assets.list'),
                    'upload' => route('admin.assets.store'),
                    'kit' => url('/admin/kit'),
                    'kitThumbs' => route('admin.kit.thumbs'),
                    'back' => route('admin.templates.index'),
                    'versions' => route('admin.templates.versions', $template),
                    'details' => route('admin.templates.details', $template),
                    'destroy' => route('admin.templates.destroy', $template),
                    'palette' => route('admin.palette'),
                    'brandFonts' => route('admin.brand-fonts'),
                    'savedInputs' => route('admin.saved-inputs'),
                    'googleFonts' => route('admin.fonts.google'),
                    'cover' => route('admin.templates.cover', $template),
                    'addFont' => route('admin.fonts.add'),
                    'export' => route('admin.templates.export', $template->root()),
                    'userView' => route('studio.show', $template->root()->slug),
                ],
            ],
        ]);
    }

    /** Save from the editor (JSON). */
    public function update(Request $request, Template $template): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'design' => ['required', 'array'],
        ]);
        $data['name'] = Template::cleanName($data['name']);
        if ($data['name'] === '') {
            return response()->json(['message' => 'Not saved: the name cannot be empty.'], 422);
        }
        if (! $template->parent_id && Template::nameTaken($data['name'], $template->id)) {
            return response()->json(['message' => 'Not saved: another template is already called “'.$data['name'].'”. Choose a different name.'], 422);
        }
        if ($template->parent_id && $template->familyNameTaken($data['name'], $template->id)) {
            return response()->json(['message' => 'Not saved: this template already has a variant called “'.$data['name'].'”. Choose a different name.'], 422);
        }
        $oldName = $template->name;

        $design = DesignSanitizer::clean($data['design']);

        // Snapshot the design that is about to be replaced (the first save keeps the original)
        $template->snapshot($request->user());

        $template->update([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'category_id' => $template->parent_id ? $template->category_id : ($data['category_id'] ?? null),
            'width' => $design['width'],
            'height' => $design['height'],
            'background' => $design['background'],
            'fields' => $design['fields'],
            'layers' => $design['layers'],
        ]);
        $template->snapshot($request->user());

        // Variants share the main template's category (and follow its new name)
        if (! $template->parent_id) {
            $template->variants()->update(['category_id' => $template->category_id]);
            $template->renameVariantsFrom($oldName);
        }

        return response()->json(['ok' => true, 'savedAt' => now()->format('H:i:s'), 'fields' => $design['fields'], 'layers' => $design['layers']]);
    }

    /** Live preview from the editor: the exact server render, scaled for the screen. */
    public function preview(Request $request, Template $template, TemplateRenderer $renderer): Response
    {
        $request->validate(['design' => ['required', 'array'], 'scale' => ['nullable', 'numeric', 'min:0.05', 'max:1']]);

        $design = DesignSanitizer::clean($request->input('design'));
        $image = $renderer->render($design, TemplateFields::samples($design['fields']), [], ['placeholders' => true]);
        $scale = (float) $request->input('scale', 1);

        if ($scale < 1) {
            $image = $renderer->scaleTo($image, max(16, (int) round($design['width'] * $scale)));
        }

        imagesavealpha($image, true);
        ob_start();
        imagepng($image, null, 1);

        return response((string) ob_get_clean(), 200, ['Content-Type' => 'image/png']);
    }

    /**
     * Hide part of the picture (a mark, a sticker, an old word): the box is painted with the
     * colours around it, as a new image the editor puts on top. Texts and drawings are left
     * out, so only what is under them is copied.
     */
    public function cover(Request $request, Template $template, TemplateRenderer $renderer): JsonResponse
    {
        $request->validate([
            'design' => ['required', 'array'],
            'x' => ['required', 'integer', 'min:-4000', 'max:4000'], 'y' => ['required', 'integer', 'min:-4000', 'max:4000'],
            'w' => ['required', 'integer', 'min:2', 'max:4000'], 'h' => ['required', 'integer', 'min:2', 'max:4000'],
            'below' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $design = DesignSanitizer::clean($request->input('design'));
        // Only the layers under the cover (and never texts or drawings) make the picture to copy
        $below = $request->filled('below') ? (int) $request->input('below') : count($design['layers']);
        $design['layers'] = array_values(array_filter(array_slice($design['layers'], 0, $below), fn ($l) => ! in_array($l['type'], ['text', 'path'], true)));
        $image = $renderer->render($design, TemplateFields::samples($design['fields']), [], ['placeholders' => true]);
        $W = imagesx($image);
        $H = imagesy($image);

        $x0 = max(0, (int) $request->input('x'));
        $y0 = max(0, (int) $request->input('y'));
        $x1 = min($W - 1, (int) $request->input('x') + (int) $request->input('w') - 1);
        $y1 = min($H - 1, (int) $request->input('y') + (int) $request->input('h') - 1);
        if ($x1 - $x0 < 1 || $y1 - $y0 < 1) {
            return response()->json(['message' => 'Draw the box over the picture.'], 422);
        }

        // The ring of pixels just outside the box tells the colours to blend across it
        $m = 3;
        $cx0 = max(0, $x0 - $m);
        $cy0 = max(0, $y0 - $m);
        $cx1 = min($W - 1, $x1 + $m);
        $cy1 = min($H - 1, $y1 + $m);
        $crop = imagecreatetruecolor($cx1 - $cx0 + 1, $cy1 - $cy0 + 1);
        imagecopy($crop, $image, 0, 0, $cx0, $cy0, $cx1 - $cx0 + 1, $cy1 - $cy0 + 1);
        [$at] = \App\Services\ImageImport\ImageToTemplate::backdrop($crop, 0, 0, $cx1 - $cx0, $cy1 - $cy0);

        $w = $x1 - $x0 + 1;
        $h = $y1 - $y0 + 1;
        $patch = imagecreatetruecolor($w, $h);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                [$r, $g, $b] = $at($x + $x0 - $cx0, $y + $y0 - $cy0);
                imagesetpixel($patch, $x, $y, (max(0, min(255, (int) round($r))) << 16) | (max(0, min(255, (int) round($g))) << 8) | max(0, min(255, (int) round($b))));
            }
        }

        $file = tempnam(sys_get_temp_dir(), 'dsc');
        try {
            imagepng($patch, $file, 9);
            $asset = \App\Services\AssetFiles::store($file, 'cover.png', 'Cover · '.$template->name);
        } finally {
            @unlink($file);
        }

        return response()->json(['asset' => (string) $asset->id, 'x' => $x0, 'y' => $y0, 'w' => $w, 'h' => $h]);
    }

    /** Copy this design as a new variant of its main template. */
    public function variant(Template $template): JsonResponse|RedirectResponse
    {
        $root = $template->root();
        $name = $root->nextVariantName();

        $variant = Template::create([
            'parent_id' => $root->id,
            'category_id' => $root->category_id,
            'name' => $name,
            'slug' => Template::uniqueSlug(str_replace(' · ', ' ', $name)),
            'description' => $template->description,
            'width' => $template->width,
            'height' => $template->height,
            'background' => $template->background,
            'fields' => $template->fields,
            'layers' => $template->layers,
            'status' => 'draft',
            'sort' => (int) $root->variants()->max('sort') + 1,
        ]);

        return request()->expectsJson()
            ? response()->json(['url' => route('admin.templates.edit', $variant)])
            : redirect()->route('admin.templates.edit', $variant);
    }

    /** Copy as a brand-new main template (variants are not copied), under a name no other template uses. */
    public function duplicate(Request $request, Template $template): RedirectResponse
    {
        $request->validate(['name' => ['nullable', 'string', 'max:120']]);
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $request->input('name')))), 0, 120);
        if ($name !== '' && Template::nameTaken($name)) {
            return back()->withErrors(['name' => "A template named “{$name}” is already here. Duplicate again with a different name."]);
        }

        $copy = $template->replicate(['slug', 'status', 'parent_id']);
        $copy->name = $name !== '' ? $name : Template::uniqueName('Copy of '.$template->name);
        $copy->slug = Template::uniqueSlug($copy->name);
        $copy->status = 'draft';
        $copy->parent_id = null;
        $copy->save();

        return redirect()->route('admin.templates.edit', $copy)->with('status', "Template copied as “{$copy->name}”.");
    }

    public function publish(Request $request, Template $template): JsonResponse|RedirectResponse
    {
        $live = $request->boolean('live');
        $template->update(['status' => $live ? 'published' : 'draft']);

        $message = $live ? 'Template is live for users.' : 'Template hidden from users.';
        if ($live && $template->parent_id && ! $template->parent->isPublished()) {
            $message .= ' Note: its main template is still a draft, so users cannot see it yet.';
        }

        return $request->expectsJson()
            ? response()->json(['status' => $template->status, 'message' => $message])
            : back()->with('status', $message);
    }

    public function reorder(Request $request): RedirectResponse
    {
        $request->validate(['order' => ['required', 'array'], 'order.*' => ['integer']]);

        DB::transaction(function () use ($request) {
            foreach (array_values($request->input('order')) as $i => $id) {
                Template::whereKey($id)->update(['sort' => $i]);
            }
        });

        return back();
    }

    public function destroy(Request $request, Template $template): JsonResponse|RedirectResponse
    {
        if ($template->parent_id === null) {
            $name = $template->name;
            $template->delete();

            return $request->expectsJson()
                ? response()->json(['url' => route('admin.templates.index'), 'message' => 'Template deleted.'])
                : redirect()->route('admin.templates.index')->with('status', "“{$name}” and its variants deleted.");
        }

        $root = $template->root();
        $name = $template->name;
        $template->delete();

        return $request->expectsJson()
            ? response()->json(['url' => route('admin.templates.edit', $root), 'message' => 'Variant deleted.'])
            : redirect()->route('admin.templates.details', $root)->withFragment('variants')->with('status', "Variant “{$name}” deleted.");
    }

    /** Details page: name, category, description, status, plans, and every variant of the template. */
    public function details(Template $template): View
    {
        $root = $template->root();

        return view('admin.templates.details', [
            'template' => $root,
            'variants' => $root->variants()->get(),
            'categories' => Category::orderBy('sort')->get(),
            'plans' => Plan::ordered()->get(),
            'selectedPlans' => $root->plans()->pluck('plans.id')->all(),
        ]);
    }

    /** Save the details page (the main template and the names/status of its variants). */
    public function saveDetails(Request $request, Template $template): RedirectResponse
    {
        $root = $template->root();
        $variants = $root->variants()->get()->keyBy('id');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'status' => ['required', 'in:draft,published'],
            'plans' => ['nullable', 'array'],
            'plans.*' => ['integer', 'exists:plans,id'],
            'variants' => ['nullable', 'array', 'max:500'],
            'variants.*.name' => ['required', 'string', 'max:120'],
            'variants.*.description' => ['nullable', 'string', 'max:255'],
            'variants.*.status' => ['required', 'in:draft,published'],
        ], [
            'name.required' => 'Type a name for the template.',
            'variants.*.name.required' => 'Every variant needs a name.',
        ]);

        $name = Template::cleanName($data['name']);
        if ($name === '') {
            return back()->withInput()->withErrors(['name' => 'Type a name for the template.']);
        }
        if (Template::nameTaken($name, $root->id)) {
            return back()->withInput()->withErrors(['name' => "Another template is already called “{$name}”. Choose a different name."]);
        }

        // Final variant names: what was typed, then "Old name · …" follows a renamed main template
        $rows = [];
        $seen = [mb_strtolower($name) => $name];
        foreach ($variants as $id => $variant) {
            $row = $data['variants'][$id] ?? null;
            $vName = $row ? Template::cleanName($row['name']) : $variant->name;
            if ($vName === '') {
                return back()->withInput()->withErrors(['variants' => 'Every variant needs a name.']);
            }
            if ($name !== $root->name && str_starts_with($vName, $root->name.' · ')) {
                $vName = mb_substr($name.mb_substr($vName, mb_strlen($root->name)), 0, 120);
            }
            $key = mb_strtolower($vName);
            if (isset($seen[$key])) {
                return back()->withInput()->withErrors(['variants' => "Two names are “{$vName}”. Give the main template and each variant its own name."]);
            }
            $seen[$key] = $vName;
            $rows[$id] = [
                'name' => $vName,
                'description' => $row ? (Template::cleanName($row['description'] ?? '') ?: null) : $variant->description,
                'status' => $row['status'] ?? $variant->status,
            ];
        }

        DB::transaction(function () use ($root, $variants, $rows, $data, $name, $request) {
            $root->update([
                'name' => $name,
                'description' => Template::cleanName($data['description'] ?? '') ?: null,
                'category_id' => $data['category_id'] ?? null,
                'status' => $data['status'],
            ] + ($request->has('options_shown') ? ['show_options' => $request->boolean('show_options')] : []));
            foreach ($rows as $id => $row) {
                $variants[$id]->update($row + ['category_id' => $root->category_id]);
            }
            if ($request->boolean('plans_shown')) {
                $root->plans()->sync($data['plans'] ?? []);
            }
        });

        $message = 'Details saved.';
        if ($data['status'] === 'draft' && collect($rows)->contains('status', 'published')) {
            $message .= ' Note: the main template is a draft, so users cannot see its variants either.';
        }

        return redirect()->route('admin.templates.details', $root)->with('status', $message);
    }

    /** Move a variant one place up or down in its template's list. */
    public function moveVariant(Request $request, Template $template): RedirectResponse
    {
        abort_if($template->parent_id === null, 404);
        $request->validate(['direction' => ['required', 'in:up,down']]);

        $root = $template->root();
        $ids = $root->variants()->pluck('id')->all();
        $at = array_search($template->id, $ids, true);
        $to = $request->input('direction') === 'up' ? $at - 1 : $at + 1;

        if ($at !== false && isset($ids[$to])) {
            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
            DB::transaction(function () use ($ids) {
                foreach ($ids as $i => $id) {
                    Template::whereKey($id)->update(['sort' => $i + 1]);
                }
            });
        }

        return redirect()->to(route('admin.templates.details', $root).'#variant-'.$template->id);
    }

    /** Saved versions of this template, newest first (for the editor's History). */
    public function versions(Template $template): JsonResponse
    {
        $versions = $template->versions()->with('user:id,name')->take(TemplateVersion::KEEP)->get();

        return response()->json($versions->map(fn (TemplateVersion $v) => [
            'id' => $v->id,
            'at' => $v->created_at?->format('d M Y, H:i'),
            'ago' => $v->created_at?->diffForHumans(),
            'by' => $v->user?->name,
            'layers' => count($v->design['layers'] ?? []),
            'inputs' => count($v->design['fields'] ?? []),
            'size' => ($v->design['width'] ?? 0).' × '.($v->design['height'] ?? 0),
            'design' => route('admin.templates.version', [$template, $v]),
        ]));
    }

    /** One version's design, to load back into the editor (the admin then saves it). */
    public function version(Template $template, TemplateVersion $version): JsonResponse
    {
        abort_unless($version->template_id === $template->id, 404);

        return response()->json(DesignSanitizer::clean($version->design));
    }

    /** Brand colours shared by every template in the editor. */
    public static function palette(): array
    {
        $colors = json_decode(Settings::raw('editor.palette') ?: '[]', true);

        return is_array($colors) ? array_values(array_filter(array_map([DesignSanitizer::class, 'color'], $colors))) : [];
    }

    /** Brand fonts shown first in every font menu of the editor. */
    public static function brandFonts(): array
    {
        $keys = json_decode(Settings::raw('editor.brand_fonts') ?: '[]', true);

        return is_array($keys) ? self::validFonts($keys) : [];
    }

    public function saveBrandFonts(Request $request): JsonResponse
    {
        $request->validate(['fonts' => ['present', 'array', 'max:12'], 'fonts.*' => ['string', 'max:30']]);
        $keys = self::validFonts($request->input('fonts', []));
        Settings::save(['editor.brand_fonts' => json_encode($keys)]);

        return response()->json($keys);
    }

    private static function validFonts(array $keys): array
    {
        $known = array_column(Fonts::options(), 'key');

        return array_values(array_unique(array_filter($keys, fn ($k) => is_string($k) && in_array($k, $known, true))));
    }

    /** Inputs the admin saved once to add to any template (Inputs → Saved inputs). */
    public static function savedInputs(): array
    {
        $inputs = json_decode(Settings::raw('editor.saved_inputs') ?: '[]', true);

        return is_array($inputs) ? TemplateFields::clean($inputs) : [];
    }

    public function saveSavedInputs(Request $request): JsonResponse
    {
        $request->validate(['inputs' => ['present', 'array', 'max:'.TemplateFields::MAX_FIELDS]]);
        $inputs = TemplateFields::clean($request->input('inputs', []));
        $json = json_encode($inputs, JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 60000) {
            return response()->json(['message' => 'Too much to save: remove a saved input or make its lists shorter.'], 422);
        }
        Settings::save(['editor.saved_inputs' => $json]);

        return response()->json($inputs);
    }

    public function savePalette(Request $request): JsonResponse
    {
        $request->validate(['colors' => ['present', 'array', 'max:40'], 'colors.*' => ['string', 'max:9']]);
        $colors = array_values(array_unique(array_filter(array_map([DesignSanitizer::class, 'color'], $request->input('colors', [])))));
        Settings::save(['editor.palette' => json_encode($colors)]);

        return response()->json($colors);
    }

    /** Thumbnail for the admin list (drafts included). */
    public function thumb(Request $request, Template $template, TemplateImages $images)
    {
        $request->attributes->set('ds_cacheable', true);

        return response()->file($images->thumbnail($template, true), [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }
}
