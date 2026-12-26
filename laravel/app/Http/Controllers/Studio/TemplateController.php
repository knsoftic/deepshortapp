<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Template;
use App\Models\User;
use App\Rendering\TemplateFields;
use App\Rendering\TemplateImages;
use App\Rendering\TemplateRenderer;
use App\Services\PhotoUploads;
use App\Services\Push\AdminAlerts;
use App\Services\Subscriptions;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Users browse live templates, fill in the fields and get a finished image.
 * Users never receive the layer data — only field names and rendered pixels.
 */
class TemplateController extends Controller
{
    public function index(Request $request): View
    {
        $categories = Category::active()->withLiveCount()->get();
        $current = $categories->firstWhere('slug', $request->query('category'));
        $search = trim((string) $request->query('q', ''));

        $templates = self::liveMain()
            ->with('category')
            ->withCount(['variants' => fn ($q) => $q->published()])
            ->when($current, fn ($q) => $q->where('category_id', $current->id))
            ->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.addcslashes($search, '%_').'%'))
            ->orderBy('sort')
            ->latest('updated_at')
            ->paginate(24)
            ->withQueryString();

        return view('pages.templates', compact('categories', 'current', 'templates', 'search') + Subscriptions::badges($request->user()));
    }

    public function show(Request $request, string $slug): View
    {
        $root = $this->liveRoot($slug, $request->user());
        $family = collect([$root])->merge($root->variants()->when(! $request->user()->isAdmin(), fn ($q) => $q->published())->get());
        $active = $family->firstWhere('slug', $request->query('v')) ?? $root;
        $canUse = Subscriptions::canUse($request->user(), $root);
        $entitled = $canUse && ! Subscriptions::watermarked($request->user(), $root);

        return view('pages.template', [
            'root' => $root,
            'active' => $active,
            'family' => $family,
            'entitled' => $entitled,
            'canUse' => $canUse,
            'unlockPlans' => $canUse ? collect() : Subscriptions::plansWith($root),
            'inputs' => $active->inputs(),
            // Bigger exports come with a plan; watermarked images are 1x only
            'scales' => $entitled ? TemplateRenderer::scalesFor($active->design()) : [1],
            'livePreview' => self::livePreview($request->user()),
            'showOptions' => self::optionsOn($request->user(), $active->inputs(), $root),
        ]);
    }

    /**
     * Live preview while typing. Only a demo: watermarked all over with the user's ID (so a
     * copied preview shows who took it), small and compressed. The clean image comes only from
     * Generate. The admin can switch it off; heavy use in one day is stopped and reported.
     */
    public function preview(Request $request, string $slug, TemplateRenderer $renderer): Response|JsonResponse
    {
        $user = $request->user();
        abort_unless(self::livePreview($user), 404);
        $template = $this->liveTemplate($slug, $user);

        if (! self::takePreviews($user, 1)) {
            return response()->json(['message' => 'Preview limit for today reached. Press Generate to make your image.'], 429);
        }

        [$values, $photos] = $this->inputs($request, $template, false);
        $image = $renderer->render($template->design(), $values, $photos, [
            'placeholders' => true,
            'watermark' => true,
            'watermark_tag' => self::tag($user),
        ]);

        return response($renderer->encode($renderer->scaleTo($image, 520), 'jpg', 68), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store, private, max-age=0',
            'X-Robots-Tag' => 'noindex, noimageindex',
        ]);
    }

    /**
     * "Show options": the same design drawn several times with new random values, so the user
     * can pick the one that looks best. Small, watermarked previews only (like the live preview);
     * the user then presses Generate for the one real image. Counts toward the daily preview limit.
     */
    public function options(Request $request, string $slug, TemplateRenderer $renderer): JsonResponse
    {
        $user = $request->user();
        $template = $this->liveTemplate($slug, $user);
        $fields = $template->inputs();
        abort_unless(self::optionsOn($user, $fields, $template->root()), 404);

        if (! self::takePreviews($user, self::OPTIONS)) {
            return response()->json(['message' => 'Preview limit for today reached. Press Generate to make your image.'], 429);
        }

        $input = (array) $request->input('values', []);
        $ranges = (array) $request->input('ranges', []);
        $tokens = (array) $request->input('photos', []);
        $design = $template->design();
        $options = [];
        for ($i = 0; $i < self::OPTIONS; $i++) {
            $rolled = [];
            foreach ($fields as $field) {
                if (in_array($field['type'], TemplateFields::RANDOM, true)) {
                    $rolled[$field['key']] = TemplateFields::random(TemplateFields::withRange($field, $ranges[$field['key']] ?? null));
                }
            }
            [$values, $photos] = TemplateFields::resolve($fields, $rolled + $input, $tokens, $user, false);
            $image = $renderer->render($design, $values, $photos, [
                'placeholders' => true,
                'watermark' => true,
                'watermark_tag' => self::tag($user),
            ]);
            $options[] = [
                'values' => $rolled,
                'image' => 'data:image/jpeg;base64,'.base64_encode($renderer->encode($renderer->scaleTo($image, 420), 'jpg', 66)),
            ];
            unset($image);
        }

        return response()->json(['options' => $options], 200, [
            'Cache-Control' => 'no-store, private, max-age=0',
            'X-Robots-Tag' => 'noindex, noimageindex',
        ]);
    }

    /** How many versions one "Show options" press draws. */
    public const OPTIONS = 6;

    /** Whether this template page gets the "Show options" button (needs a random input). */
    public static function optionsOn(User $user, array $fields, ?Template $root = null): bool
    {
        $random = collect($fields)->contains(fn ($f) => in_array($f['type'], TemplateFields::RANDOM, true));
        if (! $random || ($root && ! $root->show_options)) {
            return false;
        }

        return $user->isAdmin() || (string) Settings::get('studio.options') === '1';
    }

    /** Count previews toward the daily limit; false once it is used up. Admins are not limited. */
    private static function takePreviews(User $user, int $count): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        $key = 'previews:'.$user->id.':'.now()->format('Ymd');
        Cache::add($key, 0, now()->endOfDay());
        $total = (int) Cache::increment($key, $count);
        if ($total <= self::PREVIEWS_PER_DAY) {
            return true;
        }
        if ($total - $count <= self::PREVIEWS_PER_DAY) {
            AdminAlerts::send('security', 'Unusual preview use', "{$user->name} made more than ".self::PREVIEWS_PER_DAY.' previews today. Their previews are paused until tomorrow.', route('admin.users.show', $user, false));
        }

        return false;
    }

    /** Previews one user can make in a day before they are paused (normal use is far less). */
    public const PREVIEWS_PER_DAY = 400;

    /** Whether this user gets the live preview (admins always do). */
    public static function livePreview(User $user): bool
    {
        return $user->isAdmin() || (string) Settings::get('studio.live_preview') === '1';
    }

    /** Shown inside the watermark so a copied picture can be traced back to the account. */
    private static function tag(User $user): string
    {
        return 'ID '.$user->id;
    }

    /** Final full-size image, saved to My Designs. */
    public function generate(Request $request, string $slug, TemplateRenderer $renderer): JsonResponse
    {
        $template = $this->liveTemplate($slug, $request->user());
        $format = $request->input('format') === 'jpg' ? 'jpg' : 'png';
        [$values, $photos, $raw] = $this->inputs($request, $template, true);
        if (! Subscriptions::canUse($request->user(), $template)) {
            return response()->json(['message' => 'This template is not in your plan. Open Plans to unlock it.'], 403);
        }
        $watermark = self::watermark($request->user(), $template);
        $scale = (int) $request->input('scale', 1);
        $scale = ! $watermark && in_array($scale, TemplateRenderer::scalesFor($template->design()), true) ? $scale : 1;

        @set_time_limit(120);
        $image = $renderer->render($template->design(), $values, $photos, ['watermark' => $watermark, 'watermark_tag' => $watermark ? self::tag($request->user()) : '', 'scale' => $scale]);
        $path = "designs/{$request->user()->id}/".Str::random(40).".{$format}";
        Storage::disk('local')->put($path, $renderer->encode($image, $format));

        $design = $request->user()->designs()->create([
            'template_id' => $template->id,
            'title' => $template->root()->name.($template->parent_id ? ' · '.$template->name : ''),
            'values' => $raw,
            'path' => $path,
            'width' => imagesx($image),
            'height' => imagesy($image),
            'watermarked' => $watermark,
        ]);

        return response()->json([
            'image' => route('designs.image', $design),
            'download' => route('designs.download', $design),
            'watermarked' => $watermark,
        ]);
    }

    public function photo(Request $request): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'max:12288']]);

        return response()->json(['token' => PhotoUploads::store($request->user(), $request->file('photo'))]);
    }

    /** Thumbnail of a live template. */
    public function thumb(Request $request, Template $template, TemplateImages $images): BinaryFileResponse
    {
        abort_unless($request->user()->isAdmin() || ($template->isPublished() && $template->root()->isPublished()), 404);
        $request->attributes->set('ds_cacheable', true);

        $clean = $request->user()->isAdmin(); // users only ever get the watermarked sample

        return response()->file($images->thumbnail($template, $clean), [
            'Content-Type' => $clean ? 'image/png' : 'image/jpeg',
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Robots-Tag' => 'noindex, noimageindex',
        ]);
    }

    /** Locked templates can still be previewed, always with a watermark. */
    private static function watermark(User $user, Template $template): bool
    {
        return ! Subscriptions::canUse($user, $template) || Subscriptions::watermarked($user, $template);
    }

    public static function liveMain()
    {
        return Template::main()->published()->where(fn ($q) => $q->whereNull('category_id')->orWhereHas('category', fn ($c) => $c->where('is_active', true)));
    }

    /** Main template by slug; admins may also open drafts to test them. */
    private function liveRoot(string $slug, User $user): Template
    {
        $template = Template::main()->where('slug', $slug)->firstOrFail();
        abort_unless($template->isPublished() || $user->isAdmin(), 404);

        return $template;
    }

    /** Main template or variant by slug, only when it is visible to this user. */
    private function liveTemplate(string $slug, User $user): Template
    {
        $template = Template::where('slug', $slug)->firstOrFail();
        abort_unless($user->isAdmin() || ($template->isPublished() && $template->root()->isPublished()), 404);

        return $template;
    }

    /**
     * What the user typed / uploaded, checked against the template's inputs.
     *
     * @return array{0: array<string, string>, 1: array<string, string>, 2: array<string, string>} [render values, photo paths, raw values]
     */
    private function inputs(Request $request, Template $template, bool $strict): array
    {
        return TemplateFields::resolve(
            $template->inputs(),
            (array) $request->input('values', []),
            (array) $request->input('photos', []),
            $request->user(),
            $strict,
        );
    }
}
