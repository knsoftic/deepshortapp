<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Services\CategoryImages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CategoryController extends Controller
{
    public const ICONS = [
        'sparkle', 'star', 'crown', 'gift', 'cake', 'moon', 'heart', 'flower', 'smile', 'quote', 'music', 'camera', 'image',
        'briefcase', 'tag', 'trophy', 'graduation', 'book', 'coffee', 'car', 'flag', 'globe', 'phone', 'chat', 'bell',
        'palette', 'wand', 'grid', 'user', 'mail', 'lock', 'shield', 'clock', 'video',
    ];

    public const TONES = ['violet', 'indigo', 'blue', 'teal', 'green', 'gold', 'amber', 'pink', 'red', 'slate'];

    public function index(): View
    {
        return view('admin.categories', [
            'categories' => Category::withCount('templates')->orderBy('sort')->orderBy('name')->get(),
            'icons' => self::ICONS,
            'tones' => self::TONES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $data['slug'] = $this->uniqueSlug($data['name']);
        if ($request->hasFile('image')) {
            $data['image'] = CategoryImages::store($request->file('image'));
        }
        Category::create($data);

        return back()->with('status', 'Category added.');
    }

    public function update(Request $request, Category $category): RedirectResponse
    {
        $data = $this->validated($request);
        $old = $category->image;

        if ($request->hasFile('image')) {
            $data['image'] = CategoryImages::store($request->file('image'));
        } elseif ($request->boolean('remove_image')) {
            $data['image'] = null;
        }
        $category->update($data);

        if (array_key_exists('image', $data) && $old !== $category->image) {
            CategoryImages::delete($old);
        }

        return back()->with('status', "“{$category->name}” saved.");
    }

    public function destroy(Category $category): RedirectResponse
    {
        $image = $category->image;
        $category->delete();
        CategoryImages::delete($image);

        return back()->with('status', 'Category deleted. Its templates are now uncategorised.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'subtitle' => ['nullable', 'string', 'max:80'],
            'icon' => ['required', Rule::in(self::ICONS)],
            'tone' => ['required', Rule::in(self::TONES)],
            'sort' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'image' => ['nullable', 'file', 'max:4096', 'mimes:jpg,jpeg,png,webp,gif', 'mimetypes:image/jpeg,image/png,image/webp,image/gif'],
        ], [
            'image.max' => 'The picture can be up to 4 MB.',
            'image.mimes' => 'Choose a JPG, PNG or WEBP picture.',
            'image.mimetypes' => 'Choose a JPG, PNG or WEBP picture.',
        ]);

        $clean = fn ($v) => mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $v)) ?? ''), 0, 80);

        return [
            'name' => mb_substr($clean($data['name']), 0, 60) ?: 'Category',
            'subtitle' => $clean($data['subtitle'] ?? '') ?: null,
            'icon' => $data['icon'],
            'tone' => $data['tone'],
            'sort' => $data['sort'] ?? 0,
            'is_active' => $request->boolean('is_active'),
        ];
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'category';
        $slug = $base;

        for ($i = 2; Category::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
