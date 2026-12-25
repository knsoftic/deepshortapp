<?php

namespace App\Services;

use App\Models\DeviceChangeRequest;
use App\Models\Payment;
use App\Models\User;
use App\Services\Push\AdminAlerts;
use App\Services\Push\Notices;
use App\Support\PaymentSettings;
use App\Support\Settings;

/**
 * Paid device transfer: instead of waiting for an admin, a user pays the transfer fee
 * (set in Admin → Site settings → Devices) and the account moves to the new device
 * as soon as the payment is confirmed (gateway callback or an admin approving it).
 */
class DeviceTransfer
{
    /** Fee in whole rupees; 0 means paid transfers are off. */
    public static function fee(): int
    {
        return max(0, min(1_000_000, (int) Settings::get('device.transfer_fee')));
    }

    /** Admin accounts always need approval from a device they already use. */
    public static function availableFor(?User $user): bool
    {
        return $user !== null && ! $user->isAdmin() && self::fee() > 0
            && (PaymentSettings::gatewayReady() || PaymentSettings::manualReady());
    }

    /** The open (pending / review) transfer payment for this request, if any. */
    public static function openPayment(DeviceChangeRequest $request): ?Payment
    {
        return Payment::where('purpose', 'device_transfer')
            ->where('device_change_request_id', $request->id)
            ->whereIn('status', ['pending', 'review'])
            ->latest('id')
            ->first();
    }

    /** Called once when a transfer payment is marked paid: move the account. */
    public static function complete(Payment $payment): bool
    {
        $request = $payment->device_change_request_id
            ? DeviceChangeRequest::with('user')->find($payment->device_change_request_id)
            : null;

        if (! $request || $request->status !== 'pending' || $request->user_id !== $payment->user_id || ! $request->user) {
            AdminAlerts::send('device', 'Paid device transfer needs a look',
                ($payment->user?->name ?? 'A user').' paid Rs '.number_format($payment->amount).' for a device transfer, but the request was already '.($request?->status ?? 'removed').'. Check it and move the device or refund.',
                route('admin.payments.show', $payment, false));

            return false;
        }

        $request->approve();
        Notices::toUser($request->user, 'device', 'Account moved to your new device',
            "Transfer fee received. You can now log in on {$request->device_label}. Your old device is signed out.", route('account', [], false));
        AdminAlerts::send('device', 'Paid device transfer done',
            $request->user->name.' moved to '.$request->device_label.' (Rs '.number_format($payment->amount).')', route('admin.devices.index', [], false));

        return true;
    }
}
