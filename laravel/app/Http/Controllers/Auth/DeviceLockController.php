<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\DeviceChangeRequest;
use App\Models\User;
use App\Security\Activity;
use App\Security\DeviceGuard;
use App\Services\DeviceTransfer;
use App\Support\PaymentSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Shown when the right password is used on a device the account is not bound to.
 * The user can ask to move the account to this device, or (up to the device limit)
 * to use it on this device as well; an admin approves either.
 */
class DeviceLockController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        $user = self::blockedUser($request);

        if ($user === null) {
            return redirect()->route('login');
        }

        $token = DeviceGuard::token($request);
        $pending = $token === null ? null : DeviceChangeRequest::where('user_id', $user->getKey())
            ->where('status', 'pending')
            ->where('device_hash', DeviceGuard::hash($token))
            ->first();
        $requested = $pending?->type;
        $transferOn = DeviceTransfer::availableFor($user);

        return view('auth.device-locked', [
            'boundLabel' => $user->device_label,
            'boundId' => DeviceGuard::shortId($user->device_hash),
            'boundAt' => $user->device_bound_at,
            'currentLabel' => DeviceGuard::label($request),
            'currentId' => DeviceGuard::currentShortId($request),
            'requested' => $requested,
            'extras' => $user->extraDevices()->get(),
            'canAdd' => DeviceGuard::maxDevices($user) > 1,
            'maxDevices' => DeviceGuard::maxDevices($user),
            'transferOn' => $transferOn,
            'transferFee' => DeviceTransfer::fee(),
            'transferPayment' => $transferOn && $pending ? DeviceTransfer::openPayment($pending) : null,
            'gateway' => $transferOn && PaymentSettings::gatewayReady() ? PaymentSettings::methods() : [],
            'accounts' => $transferOn && PaymentSettings::manualReady() ? PaymentSettings::accounts() : [],
            'proofRequired' => PaymentSettings::on('manual_proof'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = self::blockedUser($request);
        $token = DeviceGuard::token($request);

        if ($user === null || $token === null) {
            return redirect()->route('login');
        }

        $type = $request->input('type') === 'add' && DeviceGuard::maxDevices($user) > 1 ? 'add' : 'move';

        DeviceChangeRequest::updateOrCreate(
            ['user_id' => $user->getKey(), 'status' => 'pending'],
            [
                'type' => $type,
                'device_hash' => DeviceGuard::hash($token),
                'device_fp_hash' => DeviceGuard::fingerprintHash($request),
                'device_label' => DeviceGuard::label($request),
                'ip_address' => $request->ip(),
            ],
        );

        Activity::log($request, 'device_change_requested', $user);
        \App\Services\Push\AdminAlerts::send('device', $type === 'add' ? 'Second device request' : 'Device change request', $user->name.' wants to use '.DeviceGuard::label($request).($type === 'add' ? ' as well' : '').' · '.\App\Support\Phone::display($user->whatsapp), route('admin.devices.index', [], false));

        return redirect()->route('device.locked')
            ->with('status', $type === 'add' ? 'Request sent. Once approved, you can log in on this device too.' : 'Request sent. You can log in on this device once it is approved.');
    }

    public static function blockedUser(Request $request): ?User
    {
        $block = $request->session()->get('device_block');

        if (! is_array($block) || ($block['until'] ?? 0) < time()) {
            return null;
        }

        return User::find($block['user_id'] ?? null);
    }
}
