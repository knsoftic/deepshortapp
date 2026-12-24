<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Template;
use App\Services\TemplatePackage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Export templates to a file and import them back (here or on another Deep Shot site). */
class TemplateTransferController extends Controller
{
    /** One template with all its variants. ?format=json gives the data only (no image/font files). */
    public function export(Request $request, Template $template): BinaryFileResponse|JsonResponse
    {
        return $this->download($request, collect([$template->root()]), 'deepshot-'.$template->root()->slug);
    }

    /** Every main template (with variants), categories and brand colours/fonts. ?status=published limits it to live ones. */
    public function exportAll(Request $request): BinaryFileResponse|JsonResponse|RedirectResponse
    {
        $roots = Template::main()
            ->when($request->query('status') === 'published', fn ($q) => $q->published())
            ->orderBy('sort')->orderBy('id')->get();

        if ($roots->isEmpty()) {
            return back()->with('status', 'There are no templates to export yet.');
        }

        return $this->download($request, $roots, 'deepshot-templates', brand: true);
    }

    /** Ticked templates on the list: export them, or make them live / hide them. */
    public function bulk(Request $request): BinaryFileResponse|RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['export', 'publish', 'unpublish'])],
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['integer'],
        ], ['ids.required' => 'Tick at least one template first.']);

        $roots = Template::main()->whereIn('id', $data['ids'])->orderBy('sort')->orderBy('id')->get();
        if ($roots->isEmpty()) {
            return back()->withErrors(['ids' => 'Tick at least one template first.']);
        }

        if ($data['action'] === 'export') {
            return $this->download($request, $roots, 'deepshot-selected');
        }

        $live = $data['action'] === 'publish';
        Template::whereIn('id', $roots->pluck('id'))->update(['status' => $live ? 'published' : 'draft']);

        return back()->with('status', $roots->count().' template(s) '.($live ? 'are now live for users.' : 'are now hidden from users (variants keep their own status).'));
    }

    public function import(Request $request): RedirectResponse
    {
        $request->validate([
            'package' => ['required', 'file', 'max:'.(int) (TemplatePackage::maxUploadBytes() / 1024)],
            'status' => ['nullable', Rule::in(TemplatePackage::STATUS_MODES)],
            'existing' => ['nullable', Rule::in(TemplatePackage::EXISTING_MODES)],
            'name' => ['nullable', 'string', 'max:120'],
        ], [
            'name.max' => 'The new name can be up to 120 characters.',
            'package.required' => 'Choose a .zip or .json file to import.',
            'package.max' => 'This file is larger than the server allows ('.TemplatePackage::maxUploadLabel().').',
        ]);

        @set_time_limit(300);
        $r = TemplatePackage::import(
            $request->file('package')->getRealPath(),
            (string) $request->input('status', 'draft'),
            (string) $request->input('existing', 'copy'),
            $request->user(),
            $request->input('name'),
        );

        $parts = array_filter([
            $r['templates'] ? "{$r['templates']} new template(s)" : null,
            $r['replaced'] ? "{$r['replaced']} updated" : null,
            $r['variants'] ? "{$r['variants']} variant(s)" : null,
            $r['assets'] ? "{$r['assets']} file(s)" : null,
            $r['reused'] ? "{$r['reused']} file(s) already here were reused" : null,
            $r['history'] ? "{$r['history']} saved version(s)" : null,
            $r['brand'] ? 'brand colours and fonts' : null,
        ]);
        $message = 'Imported: '.($parts ? implode(', ', $parts) : 'nothing new').'.'
            .($r['templates'] === 1 && $r['first'] ? ' Name: “'.$r['first']->name.'”.' : '')
            .($r['skipped'] ? " Skipped {$r['skipped']} that already exist." : '')
            .($request->input('status') === 'keep' ? '' : ' New templates are drafts — check them, then publish.');

        return $r['templates'] + $r['replaced'] === 1 && $r['first']
            ? redirect()->route('admin.templates.edit', $r['first'])->with('status', $message)
            : redirect()->route('admin.templates.index')->with('status', $message);
    }

    private function download(Request $request, Collection $roots, string $name, bool $brand = false): BinaryFileResponse|JsonResponse
    {
        $file = $name.'-'.now()->format('Y-m-d');

        if ($request->query('format') === 'json') {
            return response()->json(TemplatePackage::manifest($roots, $brand), 200, [
                'Content-Disposition' => 'attachment; filename="'.$file.'.json"',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        @set_time_limit(300);

        return response()->download(TemplatePackage::zip($roots, $brand), $file.'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}
