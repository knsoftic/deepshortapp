<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Rendering\TemplateRenderer;
use App\Services\AssetFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Image, font and video library for templates. Files are stored privately and are only
 * ever sent to admins; users only receive finished renders.
 */
class AssetController extends Controller
{
    private const MAX_KB = AssetFiles::MAX_BYTES / 1024;

    public function index(Request $request): View
    {
        $kind = in_array($request->query('kind'), ['image', 'font', 'video'], true) ? $request->query('kind') : 'image';

        return view('admin.assets', [
            'kind' => $kind,
            'assets' => Asset::where('kind', $kind)->latest()->paginate(48)->withQueryString(),
            'counts' => Asset::selectRaw('kind, count(*) as total')->groupBy('kind')->pluck('total', 'kind'),
        ]);
    }

    /** JSON list for the editor's pickers. */
    public function list(Request $request): JsonResponse
    {
        $kind = in_array($request->query('kind'), ['image', 'font', 'video'], true) ? $request->query('kind') : 'image';

        return response()->json(Asset::where('kind', $kind)->latest()->limit(500)->get()->map(fn (Asset $a) => [
            'id' => $a->id,
            'name' => $a->name,
            'width' => $a->width,
            'height' => $a->height,
            'url' => route('admin.assets.file', $a),
        ]));
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate([
            'files' => ['required', 'array', 'max:20'],
            'files.*' => ['required', 'file', 'max:'.self::MAX_KB],
            'name' => ['nullable', 'string', 'max:120'],
        ]);

        $saved = [];
        foreach ($request->file('files') as $file) {
            $saved[] = $this->save($file, $request->input('name'));
        }

        if ($request->expectsJson()) {
            return response()->json(array_map(fn (Asset $a) => [
                'id' => $a->id, 'kind' => $a->kind, 'name' => $a->name,
                'width' => $a->width, 'height' => $a->height, 'url' => route('admin.assets.file', $a),
            ], $saved));
        }

        return back()->with('status', count($saved).' file(s) uploaded.');
    }

    public function update(Request $request, Asset $asset): RedirectResponse
    {
        $asset->update($request->validate(['name' => ['required', 'string', 'max:120']]));

        return back()->with('status', 'Renamed.');
    }

    public function destroy(Asset $asset): RedirectResponse
    {
        Storage::disk('local')->delete($asset->path);
        $asset->delete();

        return back()->with('status', 'Deleted. Templates that used it will skip it.');
    }

    public function file(Request $request, Asset $asset): BinaryFileResponse
    {
        abort_unless(is_file($asset->absolutePath()), 404);
        $request->attributes->set('ds_cacheable', true);

        return response()->file($asset->absolutePath(), [
            'Content-Type' => $asset->mime,
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /** Sample text drawn with an uploaded font. */
    public function fontPreview(Request $request, Asset $asset, TemplateRenderer $renderer): Response
    {
        abort_unless($asset->isFont(), 404);
        $request->attributes->set('ds_cacheable', true);

        $image = $renderer->render([
            'width' => 600, 'height' => 120, 'background' => '#00000000',
            'layers' => [[
                'id' => 'a', 'type' => 'text', 'x' => 16, 'y' => 0, 'w' => 568, 'h' => 120, 'valign' => 'middle',
                'text' => 'Deep Shot Aa 123', 'font' => $asset->fontKey(), 'size' => 56, 'color' => '#4f46e5', 'fit' => 'shrink',
            ]],
        ]);

        return response($renderer->encode($image), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=86400']);
    }

    /** Built-in UI kit icon. */
    public function kit(Request $request, string $name): BinaryFileResponse
    {
        $path = resource_path('ui-kit/'.$name.'.png');
        abort_unless(preg_match('/^[a-z0-9-]{1,40}$/', $name) && is_file($path), 404);
        $request->attributes->set('ds_cacheable', true);

        return response()->file($path, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=86400']);
    }

    /** All UI kit icons as small data-URL thumbnails in one response (the editor's icon grid). */
    public function kitThumbs(Request $request): JsonResponse
    {
        $files = glob(resource_path('ui-kit/*.png')) ?: [];
        $key = 'ui-kit-thumbs-'.md5(implode('|', array_map(fn ($f) => basename($f).filemtime($f), $files)));

        $thumbs = Cache::rememberForever($key, function () use ($files) {
            $out = [];
            foreach ($files as $file) {
                $src = imagecreatefrompng($file);
                $small = imagecreatetruecolor(64, 64);
                imagealphablending($small, false);
                imagesavealpha($small, true);
                imagefill($small, 0, 0, imagecolorallocatealpha($small, 0, 0, 0, 127));
                imagecopyresampled($small, $src, 0, 0, 0, 0, 64, 64, imagesx($src), imagesy($src));
                ob_start();
                imagepng($small, null, 9);
                $out[basename($file, '.png')] = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
            }

            return $out;
        });

        $request->attributes->set('ds_cacheable', true);

        return response()->json($thumbs)->header('Cache-Control', 'private, max-age=86400');
    }

    /** @return list<string> */
    public static function kitIcons(): array
    {
        return array_map(fn ($f) => basename($f, '.png'), glob(resource_path('ui-kit/*.png')) ?: []);
    }

    private function save(UploadedFile $file, ?string $name): Asset
    {
        $label = $name && count(request()->file('files', [])) === 1 ? $name : null;

        return AssetFiles::store($file->getRealPath(), $file->getClientOriginalName(), $label);
    }
}
