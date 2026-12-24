@extends('layouts.app')

@section('title', 'Payment settings')

@section('content')
    <a class="back-link" href="{{ route('admin.payments.index') }}"><x-icon name="arrow-left" :size="18" /> Payments</a>

    <div class="page-head">
        <div>
            <h2>Payment settings</h2>
            <p>Turn the gateway on or off and set the accounts users send money to by hand. You can keep both on, or switch the gateway off during maintenance.</p>
        </div>
    </div>

    @if ($errors->any())<p class="alert alert-danger">{{ $errors->first() }}</p>@endif

    <form class="stack" method="POST" action="{{ route('admin.payment-settings.update') }}" autocomplete="off">
        @csrf @method('PUT')

        <section class="panel">
            <div class="panel-head">
                <h3><x-icon name="wallet" :size="18" /> Gateway · HaoxPay (Easypaisa / JazzCash)</h3>
                <span class="pill {{ $ready ? 'pill-success' : '' }}">{{ $ready ? 'Live' : 'Off' }}</span>
            </div>
            <div class="panel-body form-grid">
                <div class="span-2">
                    <label class="switch"><input type="checkbox" name="gateway_on" value="1" @checked(($values['pay.gateway_on'] ?? '0') === '1')><span class="switch-track"></span> Take payments through the gateway</label>
                </div>
                <label class="setting">
                    <span class="setting-label">Merchant ID</span>
                    <input class="input" name="merchant_id" value="{{ $values['pay.merchant_id'] ?? '' }}" inputmode="numeric" maxlength="12" placeholder="From the HaoxPay merchant panel">
                </label>
                <label class="setting">
                    <span class="setting-label">Secret key</span>
                    <input class="input" type="password" name="secret" maxlength="200" autocomplete="new-password" placeholder="{{ $hasSecret ? 'Saved. Leave empty to keep it' : 'Paste the secret key' }}">
                    <span class="setting-help">Stored encrypted and never shown again.</span>
                    @if ($hasSecret)
                        <label class="check-line"><input type="checkbox" name="remove_secret" value="1"> Remove the saved key</label>
                    @endif
                </label>
                <label class="setting span-2">
                    <span class="setting-label">API address</span>
                    <input class="input" name="gateway_url" value="{{ $values['pay.gateway_url'] ?? 'https://payment.skpay.pro' }}" maxlength="120" required>
                </label>
                <div class="setting span-2">
                    <span class="setting-label">Methods users can choose</span>
                    <div class="row wrap">
                        @foreach ($methods as $code => $label)
                            <label class="check-chip"><input type="checkbox" name="methods[]" value="{{ $code }}" @checked(in_array($code, $enabled, true))> {{ $label }}</label>
                        @endforeach
                    </div>
                    <span class="setting-help">Only tick the methods enabled for your merchant account.</span>
                </div>
                <div class="setting span-2">
                    <label class="switch"><input type="checkbox" name="callback_ip_check" value="1" @checked(($values['pay.callback_ip_check'] ?? '1') === '1')><span class="switch-track"></span> Accept payment confirmations only from the gateway's IP addresses</label>
                    <textarea class="textarea" name="callback_ips" rows="2" maxlength="500">{{ $values['pay.callback_ips'] ?? '' }}</textarea>
                    <span class="setting-help">Confirmation address (sent with every order): <span class="mono">{{ route('payments.notify') }}</span></span>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h3><x-icon name="upload" :size="18" /> Manual payments</h3>
                <span class="pill {{ $manualReady ? 'pill-success' : '' }}">{{ $manualReady ? 'Live' : 'Off' }}</span>
            </div>
            <div class="panel-body form-grid">
                <div class="span-2 stack-sm">
                    <label class="switch"><input type="checkbox" name="manual_on" value="1" @checked(($values['pay.manual_on'] ?? '1') === '1')><span class="switch-track"></span> Let users send money to these accounts and upload a receipt</label>
                    <label class="switch"><input type="checkbox" name="manual_proof" value="1" @checked(($values['pay.manual_proof'] ?? '1') === '1')><span class="switch-track"></span> Screenshot required</label>
                </div>
                <label class="setting span-2">
                    <span class="setting-label">Accounts</span>
                    <textarea class="textarea mono" name="manual_accounts" rows="4" maxlength="3000" placeholder="Easypaisa | Account title | 03001234567&#10;JazzCash | Account title | 03011234567&#10;Meezan Bank | Account title | PK00MEZN0000000000000000">{{ $values['pay.manual_accounts'] ?? '' }}</textarea>
                    <span class="setting-help">One account per line: method | account title | number. Users pick the one they paid to.</span>
                </label>
                <label class="setting span-2">
                    <span class="setting-label">Extra instructions (optional)</span>
                    <textarea class="textarea" name="manual_note" rows="2" maxlength="2000">{{ $values['pay.manual_note'] ?? '' }}</textarea>
                </label>
            </div>
        </section>

        <div class="save-bar">
            <button class="btn btn-soft btn-sm" type="submit" form="gateway-test" @disabled(! $hasSecret)><x-icon name="refresh" :size="16" /> Test gateway</button>
            <button class="btn btn-primary btn-sm" type="submit"><x-icon name="save" :size="16" /> Save</button>
        </div>
    </form>
    <form id="gateway-test" method="POST" action="{{ route('admin.payment-settings.test') }}">@csrf</form>
@endsection
