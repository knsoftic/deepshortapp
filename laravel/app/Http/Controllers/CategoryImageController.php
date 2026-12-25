<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Services\CategoryImages;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** A category's picture or logo (hidden categories only for admins). */
class CategoryImageController extends Controller
{
    public function __invoke(Category $category): BinaryFileResponse
    {
        abort_unless($category->is_active || request()->user()?->isAdmin(), 404);
        $path = CategoryImages::path($category);
        abort_unless($path, 404);
        request()->attributes->set('ds_cacheable', true);

        return response()->file($path, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
