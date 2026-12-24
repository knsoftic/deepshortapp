<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Payments\HaoxPay;
use App\Support\PaymentSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Gateway keys and the accounts shown for manual payments. The secret key is never shown again. */
class PaymentSettingsController extends Controller
{
    public function edit(): View
    {
        return view('admin.payments.settings', [
            'values' => PaymentSettings::all(),
            'methods' => PaymentSettings::METHODS,
            'enabled' => array_keys(PaymentSettings::methods()),
            'hasSecret' => PaymentSettings::hasSecret(),
            'ready' => PaymentSettings::gatewayReady(),
            'manualReady' => PaymentSettings::manualReady(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'gateway_url' => ['required', 'url:https', 'max:120'],
            'merchant_id' => ['nullable', 'string', 'regex:/^\d{1,12}$/'],
            'secret' => ['nullable', 'string', 'max:200'],
            'methods' => ['array'],
            'methods.*' => ['string', 'in:'.implode(',', array_keys(PaymentSettings::METHODS))],
            'callback_ips' => ['nullable', 'string', 'max:500'],
            'manual_accounts' => ['nullable', 'string', 'max:3000'],
            'manual_note' => ['nullable', 'string', 'max:2000'],
        ], ['merchant_id.regex' => 'The merchant ID is a number.']);

        PaymentSettings::save([
            'gateway_on' => $request->boolean('gateway_on') ? '1' : '0',
            'gateway_url' => rtrim($data['gateway_url'], '/'),
            'merchant_id' => $data['merchant_id'] ?? '',
            'gateway_methods' => implode(',', $data['methods'] ?? []),
            'callback_ip_check' => $request->boolean('callback_ip_check') ? '1' : '0',
            'callback_ips' => trim((string) ($data['callback_ips'] ?? '')),
            'manual_on' => $request->boolean('manual_on') ? '1' : '0',
            'manual_proof' => $request->boolean('manual_proof') ? '1' : '0',
            'manual_accounts' => trim(str_replace("\r\n", "\n", (string) ($data['manual_accounts'] ?? ''))),
            'manual_note' => trim(str_replace("\r\n", "\n", (string) ($data['manual_note'] ?? ''))),
        ]);

        if ($request->boolean('remove_secret')) {
            PaymentSettings::saveSecret(null);
        } elseif (filled($data['secret'] ?? null)) {
            PaymentSettings::saveSecret(trim($data['secret']));
        }

        $warning = $request->boolean('gateway_on') && ! PaymentSettings::gatewayReady()
            ? ' The gateway stays off for users until the merchant ID, secret key and at least one method are set.'
            : '';

        return back()->with('status', 'Payment settings saved.'.$warning);
    }

    public function test(HaoxPay $gateway): RedirectResponse
    {
        return back()->with('status', 'Gateway test: '.$gateway->test());
    }
}
