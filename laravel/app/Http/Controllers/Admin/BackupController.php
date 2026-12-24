<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Backups;
use App\Support\Admins;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Admin → Backups. Only the main admin: a backup holds every account's data.
 * Other admins get a 404, like non-admins do for the whole panel.
 */
class BackupController extends Controller
{
    private function ownerOnly(Request $request): void
    {
        abort_unless(Admins::isOwner($request->user()), 404);
    }

    public function index(Request $request): View
    {
        $this->ownerOnly($request);
        $backups = Backups::list();

        return view('admin.backups', [
            'backups' => $backups,
            'total' => array_sum(array_column($backups, 'size')),
            'free' => Backups::freeSpace(),
            'enabled' => Backups::enabled(),
            'keep' => Backups::keep(),
            'time' => Backups::time(),
            'lastAt' => (int) Settings::raw('backup.last_at'),
            'lastError' => Settings::raw('backup.last_error'),
            'lastErrorAt' => (int) Settings::raw('backup.last_error_at'),
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $this->ownerOnly($request);
        $data = $request->validate([
            'enabled' => ['nullable', 'in:1'],
            'keep' => ['required', 'integer', 'in:'.implode(',', Backups::KEEP)],
            'time' => ['required', 'regex:/^([01]\d|2[0-3]):00$/'],
        ]);

        Settings::save([
            'backup.enabled' => ($data['enabled'] ?? null) === '1' ? '1' : '0',
            'backup.keep' => (string) $data['keep'],
            'backup.time' => $data['time'],
        ]);
        $deleted = Backups::prune((int) $data['keep']);

        return back()->with('status', 'Backup settings saved.'.($deleted ? " Deleted {$deleted} old ".($deleted === 1 ? 'backup' : 'backups').' to keep '.$data['keep'].'.' : ''));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ownerOnly($request);
        @set_time_limit(300);

        try {
            $name = Backups::run(manual: true);
        } catch (RuntimeException $e) {
            return back()->withErrors(['backup' => 'Backup failed: '.$e->getMessage()]);
        }

        return back()->with('status', "Backup made: {$name}");
    }

    public function download(Request $request, string $name): BinaryFileResponse
    {
        $this->ownerOnly($request);
        $path = Backups::path($name);
        abort_if($path === null, 404);

        return response()->download($path, $name, [
            'Content-Type' => 'application/gzip',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Delete the ticked backups. */
    public function destroyMany(Request $request): RedirectResponse
    {
        $this->ownerOnly($request);
        $data = $request->validate([
            'names' => ['required', 'array', 'max:100'],
            'names.*' => ['string', 'max:80'],
        ], ['names.required' => 'Tick at least one backup first.']);

        $deleted = 0;
        foreach (array_unique($data['names']) as $name) {
            $deleted += Backups::delete($name) ? 1 : 0;
        }

        return back()->with('status', $deleted ? 'Deleted '.$deleted.' '.($deleted === 1 ? 'backup' : 'backups').'.' : 'Nothing was deleted.');
    }

    public function destroy(Request $request, string $name): RedirectResponse
    {
        $this->ownerOnly($request);
        abort_if(Backups::path($name) === null, 404);
        Backups::delete($name);

        return back()->with('status', "Deleted {$name}.");
    }
}
