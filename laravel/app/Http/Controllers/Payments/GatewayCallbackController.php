<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Payments\HaoxPay;
use App\Services\Payments\Payments;
use App\Support\PaymentSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * HaoxPay calls this when an order is paid or failed. Trust nothing in the request:
 * the sender IP and signature are checked, then "paid" is confirmed again with the
 * gateway's status API before any plan is activated.
 * Reply "SUCCESS" (HTTP 200) or the gateway retries up to 5 times.
 */
class GatewayCallbackController extends Controller
{
    public function __invoke(Request $request, HaoxPay $gateway): Response
    {
        $data = $request->json()->all() ?: $request->post();

        $ips = PaymentSettings::callbackIps();
        if (PaymentSettings::on('callback_ip_check') && $ips !== [] && ! in_array($request->ip(), $ips, true)) {
            Log::warning('Payment callback from an unknown IP', ['ip' => $request->ip(), 'ref' => $data['referenceId'] ?? null]);

            return $this->reply('FORBIDDEN', 403);
        }

        if (! HaoxPay::verify($data, PaymentSettings::secret()) || (string) ($data['merchantId'] ?? '') !== PaymentSettings::get('merchant_id')) {
            Log::warning('Payment callback with a bad signature', ['ip' => $request->ip(), 'ref' => $data['referenceId'] ?? null]);

            return $this->reply('SIGN ERROR', 400);
        }

        $payment = Payment::where('reference', (string) ($data['referenceId'] ?? ''))->where('method', 'gateway')->first();
        if (! $payment) {
            Log::warning('Payment callback for an unknown order', ['ref' => $data['referenceId'] ?? null]);

            return $this->reply('SUCCESS'); // nothing to retry
        }

        $stat = (int) ($data['stat'] ?? 0);
        $meta = ($payment->meta ?? []) + [];
        $meta['callback'] = array_intersect_key($data, array_flip(['payOrderId', 'amount', 'stat', 'payId', 'timestamp'])) + ['ip' => $request->ip(), 'at' => now()->toIso8601String()];
        $payment->update(['meta' => $meta]);

        if ($payment->status === 'paid') {
            return $this->reply('SUCCESS');
        }

        if ($stat === 2) {
            Payments::reject($payment, 'failed', null, 'The gateway reported the payment as failed.');

            return $this->reply('SUCCESS');
        }

        if ($stat !== 1) {
            return $this->reply('SUCCESS');
        }

        // Ask the gateway ourselves before giving anything away
        try {
            $status = $gateway->status($payment);
        } catch (RuntimeException $e) {
            $meta['confirm_error'] = $e->getMessage();
            $payment->update(['meta' => $meta]);

            return $this->reply('RETRY', 503);
        }

        $expected = $payment->amount * 100;
        if ($status['stat'] !== 1) {
            return $this->reply('RETRY', 503);
        }

        if ($status['amount'] < $expected) {
            \App\Services\Push\AdminAlerts::send('payment', 'Check payment: amount short', $payment->user?->name.' · '.$payment->reference, route('admin.payments.show', $payment, false));
            Payments::reject($payment, 'review', null, 'Gateway received Rs '.number_format($status['amount'] / 100, 2).' instead of Rs '.number_format($payment->amount).'. Check before approving.');

            return $this->reply('SUCCESS');
        }

        Payments::markPaid($payment, null, [
            'transaction_id' => $payment->transaction_id ?: (is_scalar($data['payId'] ?? null) ? mb_substr((string) $data['payId'], 0, 64) : null),
            'gateway_order_id' => $payment->gateway_order_id ?: ($status['payOrderId'] ?? null),
        ]);

        return $this->reply('SUCCESS');
    }

    private function reply(string $text, int $status = 200): Response
    {
        return response($text, $status, ['Content-Type' => 'text/plain']);
    }
}
