<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Support\PaymentSettings;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * HaoxPay (Pakistan, PKR): Easypaisa / JazzCash collection orders.
 * Docs: common rules, MD5 signature, payin/create, payin/status, payin/submitTransactionId, callback.
 * Amounts go to the gateway in paisa (1 rupee = 100 paisa).
 */
class HaoxPay
{
    public const ERRORS = [
        '-1' => 'Wrong parameters',
        '-2' => 'Wrong amount',
        '-3' => 'Wrong order number',
        '-4' => 'Wrong merchant ID',
        '-5' => 'Signature error: check the secret key',
        '-6' => 'This server\'s IP address is not allowed: add it in the HaoxPay merchant panel',
        '-7' => 'Order number already used',
        '-8' => 'Order not found',
        '-13' => 'The payment channel did not open, try again',
        '-14' => 'Amount is below the gateway minimum',
        '-15' => 'Amount is above the gateway maximum',
        '-16' => 'Callback address rejected',
        '-23' => 'Transaction failed',
        '-24' => 'Merchant account is not active',
        '-26' => 'This payment method is not enabled for your merchant account',
        '-28' => 'Payment method setup failed on the gateway',
    ];

    /** Signature: non-empty params except sign, sorted by name, "k=v&…&key=SECRET", MD5, upper case. */
    public static function sign(array $params, string $secret): string
    {
        unset($params['sign']);
        $params = array_filter($params, fn ($v) => $v !== null && ! (is_string($v) && trim($v) === '') && ! is_array($v));
        ksort($params, SORT_STRING);

        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = $key.'='.(is_bool($value) ? ($value ? 'true' : 'false') : $value);
        }
        $pairs[] = 'key='.$secret;

        return strtoupper(md5(implode('&', $pairs)));
    }

    public static function verify(array $params, string $secret): bool
    {
        return $secret !== '' && is_string($params['sign'] ?? null) && hash_equals(self::sign($params, $secret), strtoupper($params['sign']));
    }

    /** Opens a collection order and returns the cashier link the user pays on. */
    public function create(Payment $payment, string $methodCode): string
    {
        $data = $this->call('/api/pkr/payin/create', [
            'referenceId' => $payment->reference,
            'amount' => $payment->amount * 100,
            'notifyUrl' => route('payments.notify'),
            'payMethod' => '1',
            'payMethodCode' => $methodCode,
        ]);

        $url = (string) ($data['payData'] ?? '');
        if (! preg_match('#^https://[^\s]+$#i', $url)) {
            throw new RuntimeException('The gateway did not return a payment link.');
        }

        $payment->update(['gateway_order_id' => $data['orderId'] ?? null, 'meta' => ['create' => $data]]);

        return $url;
    }

    /** @return array{stat: int, amount: int, payOrderId: ?string} */
    public function status(Payment $payment): array
    {
        $data = $this->call('/api/pkr/payin/status', ['referenceId' => $payment->reference]);

        return ['stat' => (int) ($data['stat'] ?? 0), 'amount' => (int) ($data['amount'] ?? 0), 'payOrderId' => $data['payOrderId'] ?? null];
    }

    /** The user paid but the order is still open: send their transaction ID to the gateway. */
    public function submitTransactionId(Payment $payment, string $transactionId): void
    {
        $this->call('/api/pkr/payin/submitTransactionId', ['referenceId' => $payment->reference, 'transactionId' => $transactionId]);
    }

    /** Checks the merchant ID and key with a status query for an order that cannot exist. */
    public function test(): string
    {
        try {
            $this->call('/api/pkr/payin/status', ['referenceId' => 'DSTEST'.now()->format('ymdHis')]);

            return 'Connected.';
        } catch (RuntimeException $e) {
            return str_contains($e->getMessage(), 'Order not found') ? 'Connected: merchant ID and key are correct.' : $e->getMessage();
        }
    }

    private function call(string $path, array $params): array
    {
        $secret = PaymentSettings::secret();
        $merchant = PaymentSettings::get('merchant_id');
        if ($secret === '' || $merchant === '') {
            throw new RuntimeException('The payment gateway is not set up yet.');
        }

        $params = ['merchantId' => (int) $merchant] + $params + ['timestamp' => (int) floor(microtime(true) * 1000)];
        $params['sign'] = self::sign($params, $secret);

        try {
            // Always IPv4: HaoxPay only accepts the server IP listed in its merchant panel, and that is the
            // IPv4 address. Without this, a server that also has IPv6 may call over IPv6 and get code -6.
            $response = Http::timeout(20)->acceptJson()->asJson()->withOptions(['force_ip_resolve' => 'v4'])
                ->post(rtrim(PaymentSettings::get('gateway_url', 'https://payment.skpay.pro'), '/').$path, $params);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach the payment gateway. Please try again in a minute.');
        }

        $body = $response->json();
        $code = (string) ($body['code'] ?? $response->status());
        if ($code !== '200') {
            $message = self::ERRORS[$code] ?? (is_string($body['msg'] ?? null) ? $body['msg'] : 'Gateway error');
            throw new RuntimeException($message.' (code '.$code.')');
        }

        return is_array($body['data'] ?? null) ? $body['data'] : [];
    }
}
