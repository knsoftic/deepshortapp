<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\Design;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** "My Designs": images a user generated. Each file is only ever served to its owner. */
class DesignController extends Controller
{
    public function index(Request $request): View
    {
        return view('pages.designs', [
            'designs' => $request->user()->designs()->latest()->paginate(24),
        ]);
    }

    public function image(Request $request, Design $design): BinaryFileResponse
    {
        $this->authorizeOwner($request, $design);
        $request->attributes->set('ds_cacheable', true);

        return response()->file($design->absolutePath(), [
            'Content-Type' => str_ends_with($design->path, '.jpg') ? 'image/jpeg' : 'image/png',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    public function download(Request $request, Design $design): BinaryFileResponse
    {
        $this->authorizeOwner($request, $design);
        $ext = pathinfo($design->path, PATHINFO_EXTENSION);
        $name = Str::slug($design->title ?: 'design').'-'.$design->id.'.'.$ext;

        return response()->download($design->absolutePath(), $name, [
            'Content-Type' => $ext === 'jpg' ? 'image/jpeg' : 'image/png',
        ]);
    }

    public function destroy(Request $request, Design $design): RedirectResponse
    {
        $this->authorizeOwner($request, $design);
        Storage::disk('local')->delete($design->path);
        $design->delete();

        return back()->with('status', 'Design deleted.');
    }

    /** 404 (not 403) so design IDs of other users cannot be probed. */
    private function authorizeOwner(Request $request, Design $design): void
    {
        abort_unless($design->user_id === $request->user()->id && is_file($design->absolutePath()), 404);
    }
}
