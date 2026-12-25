<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Payments\CheckoutController;
use App\Models\DeviceChangeRequest;
use App\Models\Payment;
use App\Models\User;
use App\Security\Activity;
use App\Security\DeviceGuard;
use App\Services\DeviceTransfer;
use App\Services\Payments\HaoxPay;
use App\Services\Payments\Payments;
use App\Services\Push\AdminAlerts;
use App\Services\Push\Notices;
use App\Support\PaymentSettings;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Paid device transfer from the "Account locked to another device" page.
 * Only reachable right after the correct password was typed on the new device
 * (the short device_block session). The account moves once the payment is confirmed.
 */
class DeviceTransferController extends Controller
{
    public function gateway(Request $request, HaoxPay $gateway): RedirectResponse
    {
        [$user, $move] = $this->prepare($request);
        abort_unless(PaymentSettings::gatewayReady(), 404);
        $data = $request->validate(['method' => ['required', 'string', 'in:'.implode(',', array_keys(PaymentSettings::methods()))]]);

        // Still open from a moment ago: send the user back to the same payment page
        $open = DeviceTransfer::openPayment($move);
        if ($open && $open->isGateway() && $open->status === 'pending' && ($url = $open->meta['create']['payData'] ?? null)) {
            return redirect()->away($url);
        }
        if ($open) {
            return back()->withErrors(['transfer' => 'A transfer payment is already waiting for approval.']);
        }

        $payment = $this->open($request, $user, $move, 'gateway', $data['method']);

        try {
            $url = $gateway->create($payment, $data['method']);
        } catch (RuntimeException $e) {
            Payments::reject($payment, 'failed', null, $e->getMessage());

            return back()->withErrors(['transfer' => 'The payment page could not be opened: '.$e->getMessage()]);
        }

        return redirect()->away($url);
    }

    public function manual(Request $request): RedirectResponse
    {
        [$user, $move] = $this->prepare($request);
        abort_unless(PaymentSettings::manualReady(), 404);
        $accounts = PaymentSettings::accounts();

        if (DeviceTransfer::openPayment($move)) {
            return back()->withErrors(['transfer' => 'A transfer payment is already waiting for approval.']);
        }

        $request->merge(['transaction_id' => strtoupper(preg_replace('/[\s-]+/', '', (string) $request->input('transaction_id')))]);
        $data = $request->validate([
            'account' => ['required', 'integer', 'min:0', 'max:'.(count($accounts) - 1)],
            'transaction_id' => ['required', 'string', 'regex:/^[A-Z0-9]{6,40}$/'],
            'sender_number' => ['required', 'string', 'max:25'],
            'sender_name' => ['nullable', 'string', 'max:80'],
            'proof' => [PaymentSettings::on('manual_proof') ? 'required' : 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], [
            'transaction_id.regex' => 'Enter the transaction ID (TID) exactly as shown in your payment message.',
            'proof.required' => 'Add a screenshot of the payment.',
        ]);

        $sender = Phone::normalize($data['sender_number']);
        if ($sender === null) {
            throw ValidationException::withMessages(['sender_number' => 'Enter the mobile number you paid from, for example 0300 1234567.']);
        }
        if (Payment::where('transaction_id', $data['transaction_id'])->whereIn('status', ['review', 'paid'])->exists()) {
            throw ValidationException::withMessages(['transaction_id' => 'This transaction ID has already been submitted.']);
        }

        $account = $accounts[$data['account']];
        $payment = $this->open($request, $user, $move, 'manual', $account['method'].' · '.$account['number']);
        $payment->update([
            'status' => 'review',
            'transaction_id' => $data['transaction_id'],
            'sender_number' => $sender,
            'sender_name' => isset($data['sender_name']) ? mb_substr(trim(strip_tags($data['sender_name'])), 0, 80) : null,
            'proof_path' => isset($data['proof']) ? CheckoutController::saveProof($data['proof'], $user->id) : null,
        ]);

        AdminAlerts::send('payment', 'Device transfer to approve: Rs '.number_format($payment->amount), $user->name.' · '.$move->device_label.' · TID '.$payment->transaction_id, route('admin.payments.show', $payment, false));

        return redirect()->route('device.locked')->with('status', 'Payment sent. Your account moves to this device as soon as it is approved — then log in again here.');
    }

    /** "I have paid": ask the gateway right away instead of waiting for its callback. */
    public function check(Request $request, HaoxPay $gateway): RedirectResponse
    {
        [, $move] = $this->prepare($request);
        $payment = DeviceTransfer::openPayment($move);

        if (! $payment || ! $payment->isGateway() || $payment->status !== 'pending') {
            return back();
        }

        try {
            $status = $gateway->status($payment);
        } catch (RuntimeException $e) {
            return back()->withErrors(['transfer' => $e->getMessage()]);
        }

        if ($status['stat'] === 1 && $status['amount'] >= $payment->amount * 100) {
            Payments::markPaid($payment);

            return redirect()->route('login')->with('status', 'Payment received and your account moved to this device. Log in again now.');
        }
        if ($status['stat'] === 2) {
            Payments::reject($payment, 'failed', null, 'The gateway reported the payment as failed.');

            return back()->withErrors(['transfer' => 'The payment did not go through. You can start a new one.']);
        }

        return back()->with('status', 'Not received yet. If you have paid, wait a minute and check again.');
    }

    /** @return array{0: User, 1: DeviceChangeRequest} the blocked user and their pending "move" request for this device */
    private function prepare(Request $request): array
    {
        $user = DeviceLockController::blockedUser($request);
        $token = DeviceGuard::token($request);

        if ($user === null || $token === null) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(redirect()->route('login'));
        }
        abort_unless(DeviceTransfer::availableFor($user), 404);

        $hash = DeviceGuard::hash($token);
        $move = DeviceChangeRequest::where('user_id', $user->id)->where('status', 'pending')->first();

        if (! $move || ! hash_equals($move->device_hash, $hash) || $move->type !== 'move') {
            if ($move && DeviceTransfer::openPayment($move)) {
                throw ValidationException::withMessages(['transfer' => 'A transfer payment for another device is still open. Wait for it to finish first.']);
            }
            $move = DeviceChangeRequest::updateOrCreate(
                ['user_id' => $user->id, 'status' => 'pending'],
                [
                    'type' => 'move',
                    'device_hash' => $hash,
                    'device_fp_hash' => DeviceGuard::fingerprintHash($request),
                    'device_label' => DeviceGuard::label($request),
                    'ip_address' => $request->ip(),
                ],
            );
        }

        return [$user, $move];
    }

    private function open(Request $request, User $user, DeviceChangeRequest $move, string $method, string $channel): Payment
    {
        $payment = $user->payments()->create([
            'purpose' => 'device_transfer',
            'device_change_request_id' => $move->id,
            'plan_id' => null,
            'plan_name' => 'Device transfer',
            'method' => $method,
            'channel' => mb_substr($channel, 0, 60),
            'reference' => Payment::newReference(),
            'amount' => DeviceTransfer::fee(),
            'status' => 'pending',
            'ip_address' => $request->ip(),
        ]);

        // The account owner hears about it on the device they use now
        Activity::log($request, 'device_transfer_started', $user);
        Notices::toUser($user, 'device', 'Moving your account to a new device',
            "Someone with your password started a paid move to {$move->device_label}. If this was not you, message us in chat right away and change your password.", route('chat', [], false));

        return $payment;
    }
}
