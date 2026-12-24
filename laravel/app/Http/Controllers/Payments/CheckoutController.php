<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Plan;
use App\Services\Payments\HaoxPay;
use App\Services\Push\AdminAlerts;
use App\Services\Payments\Payments;
use App\Support\PaymentSettings;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Buying a plan: pay through the gateway (Easypaisa / JazzCash) or send money by hand
 * and upload the receipt for an admin to approve. The plan starts only once paid.
 */
class CheckoutController extends Controller
{
    public function show(Request $request, Plan $plan): View
    {
        abort_unless($plan->is_active && ! $plan->is_free, 404);

        return view('pages.checkout', [
            'plan' => $plan,
            'gateway' => PaymentSettings::gatewayReady() ? PaymentSettings::methods() : [],
            'accounts' => PaymentSettings::manualReady() ? PaymentSettings::accounts() : [],
            'proofRequired' => PaymentSettings::on('manual_proof'),
            'instructions' => PaymentSettings::get('manual_note'),
        ]);
    }

    public function gateway(Request $request, Plan $plan, HaoxPay $gateway): RedirectResponse
    {
        abort_unless($plan->is_active && ! $plan->is_free && PaymentSettings::gatewayReady(), 404);
        $data = $request->validate(['method' => ['required', 'string', 'in:'.implode(',', array_keys(PaymentSettings::methods()))]]);

        $payment = $this->open($request, $plan, 'gateway', $data['method']);

        try {
            $url = $gateway->create($payment, $data['method']);
        } catch (RuntimeException $e) {
            Payments::reject($payment, 'failed', null, $e->getMessage());

            return back()->withErrors(['method' => 'The payment page could not be opened: '.$e->getMessage()]);
        }

        return redirect()->route('payments.show', $payment)->with('pay_url', $url);
    }

    public function manual(Request $request, Plan $plan): RedirectResponse
    {
        abort_unless($plan->is_active && ! $plan->is_free && PaymentSettings::manualReady(), 404);
        $accounts = PaymentSettings::accounts();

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

        // One transaction ID can only buy one plan
        $used = Payment::where('transaction_id', $data['transaction_id'])->whereIn('status', ['review', 'paid'])->exists();
        if ($used) {
            throw ValidationException::withMessages(['transaction_id' => 'This transaction ID has already been submitted.']);
        }

        if ($request->user()->payments()->where('status', 'review')->count() >= 3) {
            throw ValidationException::withMessages(['transaction_id' => 'You already have payments waiting for approval. Please wait for them to be checked.']);
        }

        $account = $accounts[$data['account']];
        $payment = $this->open($request, $plan, 'manual', $account['method'].' · '.$account['number']);
        $payment->update([
            'status' => 'review',
            'transaction_id' => $data['transaction_id'],
            'sender_number' => $sender,
            'sender_name' => $data['sender_name'] ?? null,
            'proof_path' => isset($data['proof']) ? $this->storeProof($request, $data['proof']) : null,
        ]);

        AdminAlerts::send('payment', 'Payment to approve: Rs '.number_format($payment->amount), $request->user()->name.' · '.$payment->plan_name.' · TID '.$payment->transaction_id, route('admin.payments.show', $payment, false));

        return redirect()->route('payments.show', $payment)->with('status', 'Payment sent for approval. Your plan starts as soon as it is checked.');
    }

    public function payment(Request $request, Payment $payment): View
    {
        $this->own($request, $payment);

        return view('pages.payment', [
            'payment' => $payment->load('plan'),
            'payUrl' => session('pay_url') ?? ($payment->status === 'pending' ? ($payment->meta['create']['payData'] ?? null) : null),
        ]);
    }

    /** "I have paid": ask the gateway right away instead of waiting for its callback. */
    public function check(Request $request, Payment $payment, HaoxPay $gateway): RedirectResponse
    {
        $this->own($request, $payment);
        abort_unless($payment->isGateway(), 404);

        if ($payment->status !== 'pending') {
            return back();
        }

        try {
            $status = $gateway->status($payment);
        } catch (RuntimeException $e) {
            return back()->withErrors(['check' => $e->getMessage()]);
        }

        if ($status['stat'] === 1 && $status['amount'] >= $payment->amount * 100) {
            Payments::markPaid($payment);

            return back()->with('status', 'Payment received. Your plan is active.');
        }
        if ($status['stat'] === 2) {
            Payments::reject($payment, 'failed', null, 'The gateway reported the payment as failed.');

            return back()->withErrors(['check' => 'The payment did not go through. You can start a new one.']);
        }

        return back()->with('status', 'Not received yet. If you have paid, wait a minute and check again, or send your transaction ID below.');
    }

    /** Paid, but the order is still open: hand the transaction ID to the gateway. */
    public function transaction(Request $request, Payment $payment, HaoxPay $gateway): RedirectResponse
    {
        $this->own($request, $payment);
        abort_unless($payment->isGateway() && $payment->status === 'pending', 404);

        $request->merge(['transaction_id' => strtoupper(preg_replace('/[\s-]+/', '', (string) $request->input('transaction_id')))]);
        $data = $request->validate(['transaction_id' => ['required', 'string', 'regex:/^[A-Z0-9]{6,40}$/']]);

        try {
            $gateway->submitTransactionId($payment, $data['transaction_id']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['transaction_id' => $e->getMessage()]);
        }

        $payment->update(['transaction_id' => $data['transaction_id']]);

        return back()->with('status', 'Transaction ID sent. The payment is confirmed automatically once the gateway matches it.');
    }

    /** The receipt screenshot: its owner and admins only. */
    public function proof(Request $request, Payment $payment): BinaryFileResponse
    {
        abort_unless($request->user()->isAdmin() || $payment->user_id === $request->user()->id, 404);
        abort_unless($payment->proof_path && Storage::disk('local')->exists($payment->proof_path), 404);

        return response()->file(Storage::disk('local')->path($payment->proof_path), [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function open(Request $request, Plan $plan, string $method, string $channel): Payment
    {
        return $request->user()->payments()->create([
            'plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'method' => $method,
            'channel' => mb_substr($channel, 0, 60),
            'reference' => Payment::newReference(),
            'amount' => $plan->price,
            'status' => 'pending',
            'ip_address' => $request->ip(),
        ]);
    }

    private function own(Request $request, Payment $payment): void
    {
        abort_unless($payment->user_id === $request->user()->id, 404);
    }

    /** Re-drawn as a fresh JPEG (max 1600 px), so nothing but pixels is kept. */
    private function storeProof(Request $request, UploadedFile $file): string
    {
        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if (! $image) {
            throw ValidationException::withMessages(['proof' => 'This screenshot could not be read. Try a JPG or PNG.']);
        }

        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1, 1600 / max($w, $h));
        $out = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $image, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);

        ob_start();
        imagejpeg($out, null, 85);
        $path = 'payments/'.$request->user()->id.'/'.Str::random(40).'.jpg';
        Storage::disk('local')->put($path, (string) ob_get_clean());

        return $path;
    }
}
