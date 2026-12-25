<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Backups;
use App\Services\OffsiteBackup;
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
            'filesMode' => Backups::filesMode(),
            'filesAt' => (int) Settings::raw('backup.files_at'),
            'filesError' => Settings::raw('backup.files_error'),
            'filesErrorAt' => (int) Settings::raw('backup.files_error_at'),
            'offsite' => OffsiteBackup::config(),
            'offsiteReady' => OffsiteBackup::ready(),
            'offsiteAt' => (int) Settings::raw('offsite.last_at'),
            'offsiteName' => Settings::raw('offsite.last_name'),
            'offsiteError' => Settings::raw('offsite.last_error'),
            'offsiteErrorAt' => (int) Settings::raw('offsite.last_error_at'),
            'canLock' => OffsiteBackup::canLock(),
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $this->ownerOnly($request);
        $data = $request->validate([
            'enabled' => ['nullable', 'in:1'],
            'keep' => ['required', 'integer', 'in:'.implode(',', Backups::KEEP)],
            'time' => ['required', 'regex:/^([01]\d|2[0-3]):00$/'],
            'files' => ['nullable', 'in:'.implode(',', array_keys(Backups::FILES_MODES))],
        ]);

        Settings::save([
            'backup.enabled' => ($data['enabled'] ?? null) === '1' ? '1' : '0',
            'backup.keep' => (string) $data['keep'],
            'backup.time' => $data['time'],
            'backup.files' => $data['files'] ?? Backups::filesMode(),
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

    /** Back up the uploaded files now. */
    public function storeFiles(Request $request): RedirectResponse
    {
        $this->ownerOnly($request);

        try {
            $name = Backups::runFiles(manual: true);
        } catch (RuntimeException $e) {
            return back()->withErrors(['backup' => 'Files backup failed: '.$e->getMessage()]);
        }

        return back()->with('status', "Files backup made: {$name}".(OffsiteBackup::on() ? (Settings::raw('offsite.last_name') === $name ? ' and copied off-site.' : ' (the off-site copy failed, see below).') : ''));
    }

    /** Off-site copy: where to send backups (S3-compatible storage). */
    public function offsite(Request $request): RedirectResponse
    {
        $this->ownerOnly($request);
        $data = $request->validate([
            'on' => ['nullable', 'in:1'],
            'provider' => ['required', 'in:'.implode(',', array_keys(OffsiteBackup::PROVIDERS))],
            'endpoint' => ['required', 'string', 'max:200'],
            'region' => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9-]*$/'],
            'bucket' => ['required', 'string', 'min:3', 'max:63', 'regex:/^[a-z0-9][a-z0-9.\-]*[a-z0-9]$/'],
            'key_id' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9_\-\/+=]+$/'],
            'secret' => [OffsiteBackup::secret() === '' ? 'required' : 'nullable', 'string', 'max:200'],
            'prefix' => ['nullable', 'string', 'max:60'],
            'keep' => ['required', 'integer', 'in:'.implode(',', OffsiteBackup::KEEP)],
            'password' => ['nullable', 'string', 'min:10', 'max:100', 'confirmed'],
            'remove_password' => ['nullable', 'in:1'],
        ], [
            'bucket.regex' => 'Bucket names use small letters, numbers, dots and dashes.',
            'region.regex' => 'Regions look like us-west-004 or auto.',
            'secret.required' => 'Enter the secret key.',
            'password.confirmed' => 'The two passwords are not the same.',
        ]);

        if ($problem = OffsiteBackup::endpointProblem($data['endpoint'])) {
            return back()->withErrors(['endpoint' => $problem])->withInput($request->except('secret', 'password', 'password_confirmation'));
        }
        if (filled($data['password'] ?? null) && ! OffsiteBackup::canLock()) {
            return back()->withErrors(['password' => 'This server cannot make password-locked zip files, so a password cannot be used.'])->withInput($request->except('secret', 'password', 'password_confirmation'));
        }

        OffsiteBackup::save($data);

        if ($request->boolean('test_now')) {
            return $this->offsiteTest($request);
        }

        return back()->with('status', 'Off-site settings saved.'.(OffsiteBackup::on() ? ' New backups are copied there.' : ''));
    }

    public function offsiteTest(Request $request): RedirectResponse
    {
        $this->ownerOnly($request);
        if (! OffsiteBackup::ready()) {
            return back()->withErrors(['offsite' => 'Fill in all the storage details first.']);
        }

        try {
            OffsiteBackup::test();
        } catch (\Throwable $e) {
            return back()->withErrors(['offsite' => 'Test failed: '.($e instanceof RuntimeException ? $e->getMessage() : 'the storage could not be reached.')]);
        }

        return back()->with('status', 'Test passed: a small file was uploaded to the storage and deleted again.');
    }

    public function download(Request $request, string $name): BinaryFileResponse
    {
        $this->ownerOnly($request);
        $path = Backups::path($name);
        abort_if($path === null, 404);

        return response()->download($path, $name, [
            'Content-Type' => str_ends_with($name, '.zip') ? 'application/zip' : 'application/gzip',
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
