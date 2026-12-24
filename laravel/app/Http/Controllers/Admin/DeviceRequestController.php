<?php

namespace App\Http\Controllers\Admin;

use App\Services\Push\Notices;
use App\Http\Controllers\Controller;
use App\Models\DeviceChangeRequest;
use App\Security\DeviceGuard;
use App\Models\User;
use App\Models\UserDevice;
use App\Security\Activity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DeviceRequestController extends Controller
{
    public function index(): View
    {
        $pending = DeviceChangeRequest::with(['user', 'user.extraDevices'])->where('status', 'pending')->latest()->get();
        $recent = DeviceChangeRequest::with('user')->where('status', '!=', 'pending')->latest('resolved_at')->limit(15)->get();

        $shortId = fn (?string $hash) => $hash ? DeviceGuard::shortId($hash) : '';

        $maxDevices = DeviceGuard::maxDevices();

        return view('admin.devices', compact('pending', 'recent', 'shortId', 'maxDevices'));
    }

    /** as=move replaces the first device; as=add keeps it and allows this one too (up to the limit). */
    public function approve(Request $request, DeviceChangeRequest $deviceRequest): RedirectResponse
    {
        abort_unless($deviceRequest->status === 'pending', 404);
        $deviceRequest->load('user');
        $user = $deviceRequest->user;

        if ($request->input('as') === 'add') {
            if (DeviceGuard::deviceCount($user) >= DeviceGuard::maxDevices($user)) {
                return back()->withErrors(['device' => "{$user->name} already has ".DeviceGuard::maxDevices($user).' devices. Remove one on their profile first, or approve as a move.']);
            }
            if ($user->device_hash !== null && hash_equals($user->device_hash, $deviceRequest->device_hash)) {
                $deviceRequest->update(['status' => 'approved', 'resolved_at' => now()]);

                return back()->with('status', 'That device is already linked.');
            }
            $deviceRequest->approveAsExtra($request->user());
            Activity::log($request, 'device_added', $user);
            Notices::toUser($user, 'device', 'New device approved', "{$deviceRequest->device_label} can now open your account as well.", route('account', [], false));

            return back()->with('status', "{$user->name} can now use {$deviceRequest->device_label} as well.");
        }

        $deviceRequest->approve();
        Notices::toUser($user, 'device', 'Account moved to your new device', "You can now use {$deviceRequest->device_label}. Your old device is signed out.", route('account', [], false));

        return back()->with('status', "{$user->name} moved to {$deviceRequest->device_label}.");
    }

    /** Take an extra device away; it is signed out on its next request. */
    public function remove(Request $request, User $user, UserDevice $device): RedirectResponse
    {
        abort_unless($device->user_id === $user->id, 404);
        $device->delete();
        Activity::log($request, 'device_removed', $user);

        return back()->with('status', 'Device removed. It is signed out now.');
    }

    public function reject(DeviceChangeRequest $deviceRequest): RedirectResponse
    {
        abort_unless($deviceRequest->status === 'pending', 404);
        $deviceRequest->reject();
        if ($deviceRequest->user) {
            Notices::toUser($deviceRequest->user, 'device', 'Device request declined', "{$deviceRequest->device_label} was not added to your account. Message us in chat if this was you.", route('chat', [], false));
        }

        return back()->with('status', 'Request rejected.');
    }
}
