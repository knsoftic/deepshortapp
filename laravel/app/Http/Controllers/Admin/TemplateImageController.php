<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Services\ImageImport\ImageToTemplate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Admin → Templates → "From an image": upload a design, get an editable draft. */
class TemplateImageController extends Controller
{
    public function create(ImageToTemplate $importer): View
    {
        return view('admin.templates.from-image', [
            'categories' => Category::orderBy('sort')->get(),
            'canRead' => $importer->canReadWords(),
            'aiLabel' => app(\App\Services\ImageImport\ConfiguredTextReader::class)->label(),
            'maxMb' => (int) floor(min(20, $this->uploadLimitMb())),
        ]);
    }

    public function store(Request $request, ImageToTemplate $importer): RedirectResponse
    {
        $data = $request->validate([
            'image' => ['required', 'file', 'mimetypes:image/png,image/jpeg,image/webp', 'max:20480'],
            'name' => ['required', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'read_words' => ['nullable', 'boolean'],
            'offline_words' => ['nullable', 'string', 'max:300000'],
            'rights' => ['accepted'],
        ], [
            'rights.accepted' => 'Please confirm you own this design or have the rights to use it.',
        ]);

        $result = $importer->import(
            $request->file('image')->getRealPath(),
            strip_tags($data['name']),
            $data['category_id'] ?? null,
            (bool) ($data['read_words'] ?? false),
            $this->offlineWords($data['offline_words'] ?? null),
        );

        $message = $result['texts'] === 0
            ? 'Template created. No text was found, so the image is the only layer.'
            : "Template created with {$result['texts']} editable text ".($result['texts'] === 1 ? 'layer' : 'layers').'.'
                .match ($result['read']) {
                    'ai' => ' Words were read by AI; check them.',
                    'offline' => ' Words were read offline; check them, it can miss decorative letters.',
                    default => ' Type the real words over the placeholders.',
                }
                .' Each text sits in a group with the cover that hides the old words: delete the group to bring the original back.';

        return redirect()->route('admin.templates.edit', $result['template'])->with('status', $message);
    }

    /**
     * Words the browser read offline: {"w", "h", "items": [{"text", "x", "y", "w", "h"}]}.
     * Only well-formed items are kept; anything else is ignored.
     */
    private function offlineWords(?string $json): ?array
    {
        $data = $json ? json_decode($json, true) : null;
        $w = (int) ($data['w'] ?? 0);
        $h = (int) ($data['h'] ?? 0);
        if (! is_array($data) || $w < 1 || $h < 1 || $w > 20000 || $h > 20000 || ! is_array($data['items'] ?? null)) {
            return null;
        }

        $items = [];
        foreach (array_slice($data['items'], 0, 200) as $item) {
            $text = is_array($item) && is_string($item['text'] ?? null) ? trim(strip_tags($item['text'])) : '';
            $box = array_map(fn ($k) => is_numeric($item[$k] ?? null) ? (float) $item[$k] : -1.0, ['x', 'y', 'w', 'h']);
            if ($text === '' || min($box) < 0 || $box[2] <= 0 || $box[3] <= 0) {
                continue;
            }
            $items[] = ['text' => mb_substr($text, 0, 500), 'x' => $box[0], 'y' => $box[1], 'w' => $box[2], 'h' => $box[3]];
        }

        return ['w' => $w, 'h' => $h, 'items' => $items];
    }

    private function uploadLimitMb(): float
    {
        $toMb = function (string $v): float {
            $n = (float) $v;

            return match (strtolower(substr(trim($v), -1))) {
                'g' => $n * 1024,
                'k' => $n / 1024,
                'm' => $n,
                default => $n / 1048576,
            };
        };

        return max(1, min($toMb((string) ini_get('upload_max_filesize')), $toMb((string) ini_get('post_max_size'))));
    }
}
