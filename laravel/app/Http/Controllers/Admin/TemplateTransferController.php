<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Template;
use App\Services\TemplatePackage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Export templates to a file and import them back (here or on another Deep Shot site). */
class TemplateTransferController extends Controller
{
    /** One template with all its variants. ?format=json gives the design only (no image/font files). */
    public function export(Request $request, Template $template): BinaryFileResponse|JsonResponse
    {
        return $this->download($request, collect([$template->root()]), 'deepshot-'.$template->root()->slug);
    }

    /** Every main template (with variants). ?status=published limits it to live ones. */
    public function exportAll(Request $request): BinaryFileResponse|JsonResponse|RedirectResponse
    {
        $roots = Template::main()
            ->when($request->query('status') === 'published', fn ($q) => $q->published())
            ->orderBy('sort')->orderBy('id')->get();

        if ($roots->isEmpty()) {
            return back()->with('status', 'There are no templates to export yet.');
        }

        return $this->download($request, $roots, 'deepshot-templates');
    }

    public function import(Request $request): RedirectResponse
    {
        $request->validate([
            'package' => ['required', 'file', 'max:'.(int) (TemplatePackage::maxUploadBytes() / 1024)],
        ], [
            'package.max' => 'This file is larger than the server allows ('.TemplatePackage::maxUploadLabel().').',
        ]);

        @set_time_limit(300);
        $result = TemplatePackage::import($request->file('package')->getRealPath());

        $message = "Imported {$result['templates']} template(s)"
            .($result['variants'] ? " with {$result['variants']} variant(s)" : '')
            .($result['assets'] ? " and {$result['assets']} file(s)" : '')
            .'. They are drafts — check them, then publish.';

        return $result['templates'] === 1 && $result['first']
            ? redirect()->route('admin.templates.edit', $result['first'])->with('status', $message)
            : redirect()->route('admin.templates.index', ['status' => 'draft'])->with('status', $message);
    }

    private function download(Request $request, $roots, string $name): BinaryFileResponse|JsonResponse
    {
        $file = $name.'-'.now()->format('Y-m-d');

        if ($request->query('format') === 'json') {
            return response()->json(TemplatePackage::manifest($roots), 200, [
                'Content-Disposition' => 'attachment; filename="'.$file.'.json"',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        @set_time_limit(300);

        return response()->download(TemplatePackage::zip($roots), $file.'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}
