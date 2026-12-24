<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CategoryController extends Controller
{
    public const ICONS = ['sparkle', 'cake', 'moon', 'heart', 'quote', 'briefcase', 'phone', 'image', 'crown', 'grid', 'user', 'mail', 'lock', 'shield', 'clock'];

    public const TONES = ['violet', 'blue', 'pink', 'green', 'red', 'amber'];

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
        Category::create($data);

        return back()->with('status', 'Category added.');
    }

    public function update(Request $request, Category $category): RedirectResponse
    {
        $category->update($this->validated($request));

        return back()->with('status', 'Category saved.');
    }

    public function destroy(Category $category): RedirectResponse
    {
        $category->delete();

        return back()->with('status', 'Category deleted. Its templates are now uncategorised.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'icon' => ['required', Rule::in(self::ICONS)],
            'tone' => ['required', Rule::in(self::TONES)],
            'sort' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);

        return $data + ['sort' => 0, 'is_active' => $request->boolean('is_active')];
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
