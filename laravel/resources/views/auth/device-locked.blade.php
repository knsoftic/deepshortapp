@extends('layouts.auth')

@section('title', 'Device locked')

@section('content')
    <div class="lock-badge"><x-icon name="shield" :size="30" /></div>
    <h1 class="auth-title">Account locked to another device</h1>
    <p class="auth-sub">For security, your account works only on devices our team has approved.</p>

    @include('partials.flash')

    <dl class="device-list">
        <div>
            <dt>Locked to</dt>
            <dd>{{ $boundLabel ?? 'Another device' }} <span class="device-id">{{ $boundId }}</span>@if ($boundAt) <small>since {{ $boundAt->format('d M Y') }}</small>@endif</dd>
            @foreach ($extras as $extra)
                <dd>{{ $extra->device_label ?? 'Another device' }} <span class="device-id">{{ \App\Security\DeviceGuard::shortId($extra->device_hash) }}</span></dd>
            @endforeach
        </div>
        <div>
            <dt>This device</dt>
            <dd>{{ $currentLabel }} <span class="device-id">{{ $currentId }}</span></dd>
        </div>
    </dl>

    @if ($requested)
        <div class="alert alert-info" role="status">
            <x-icon name="clock" :size="18" />
            <span>{{ $requested === 'add' ? 'Your request to use this device as well is pending.' : 'Your request to move to this device is pending.' }} Once approved, log in again on this device.</span>
        </div>
    @else
        <form method="POST" action="{{ route('device.request') }}" class="form device-choice">
            @csrf
            <input type="hidden" name="fp" data-fp>
            <button type="submit" name="type" value="move" class="btn btn-primary btn-block">Move my account to this device</button>
            @if ($canAdd)
                <button type="submit" name="type" value="add" class="btn btn-outline btn-block">Use it on both devices</button>
                <small class="muted">Up to {{ $maxDevices }} devices, only after our team approves.</small>
            @endif
        </form>
    @endif

    @if ($transferOn)
        <section class="transfer-card" id="transfer">
            <div class="transfer-head">
                <span class="transfer-icon"><x-icon name="phone" :size="20" /></span>
                <div>
                    <strong>Move right away · Rs {{ number_format($transferFee) }}</strong>
                    <small>No waiting for approval: pay the transfer fee and your account moves to this device as soon as the payment is confirmed.</small>
                </div>
            </div>
            @error('transfer')<p class="alert alert-error">{{ $message }}</p>@enderror

            @if ($transferPayment && $transferPayment->status === 'review')
                <p class="alert alert-info"><x-icon name="clock" :size="18" /> <span>Payment {{ $transferPayment->reference }} (TID {{ $transferPayment->transaction_id }}) is being checked. Your account moves here once it is approved — then log in again on this device.</span></p>
            @elseif ($transferPayment && $transferPayment->status === 'pending' && $transferPayment->isGateway())
                <p class="muted small">Payment {{ $transferPayment->reference }} is open. Finish it on the payment page, then press “I have paid”.</p>
                <div class="transfer-actions">
                    @if ($url = $transferPayment->meta['create']['payData'] ?? null)
                        <a class="btn btn-primary" href="{{ $url }}" rel="noopener noreferrer">Open payment page</a>
                    @endif
                    <form method="POST" action="{{ route('device.transfer.check') }}">@csrf<button class="btn btn-outline" type="submit">I have paid — check</button></form>
                </div>
            @else
                @if ($gateway)
                    <form method="POST" action="{{ route('device.transfer.gateway') }}" class="transfer-actions">
                        @csrf
                        @foreach ($gateway as $code => $label)
                            <button class="btn btn-primary" type="submit" name="method" value="{{ $code }}">Pay with {{ $label }}</button>
                        @endforeach
                    </form>
                @endif
                @if ($accounts)
                    <details class="transfer-manual" @if ($errors->hasAny(['transaction_id', 'sender_number', 'proof', 'account'])) open @endif>
                        <summary>{{ $gateway ? 'Or send the fee by hand' : 'Send the fee and add the receipt' }}</summary>
                        <form method="POST" action="{{ route('device.transfer.manual') }}" enctype="multipart/form-data" class="form">
                            @csrf
                            <label class="field">
                                <span class="field-label">Sent to</span>
                                <select class="select" name="account">
                                    @foreach ($accounts as $i => $account)
                                        <option value="{{ $i }}" @selected((string) old('account') === (string) $i)>{{ $account['method'] }} · {{ $account['title'] }} · {{ $account['number'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="field">
                                <span class="field-label">Transaction ID (TID)</span>
                                <input class="input" name="transaction_id" value="{{ old('transaction_id') }}" maxlength="40" required autocomplete="off">
                                @error('transaction_id')<span class="field-error">{{ $message }}</span>@enderror
                            </label>
                            <label class="field">
                                <span class="field-label">Number you paid from</span>
                                <input class="input" name="sender_number" value="{{ old('sender_number') }}" maxlength="25" inputmode="tel" required>
                                @error('sender_number')<span class="field-error">{{ $message }}</span>@enderror
                            </label>
                            <label class="field">
                                <span class="field-label">Name on that account <small class="muted">(optional)</small></span>
                                <input class="input" name="sender_name" value="{{ old('sender_name') }}" maxlength="80">
                            </label>
                            <label class="field">
                                <span class="field-label">Payment screenshot @unless ($proofRequired)<small class="muted">(optional)</small>@endunless</span>
                                <input class="input" type="file" name="proof" accept="image/jpeg,image/png,image/webp" @required($proofRequired)>
                                @error('proof')<span class="field-error">{{ $message }}</span>@enderror
                            </label>
                            <button class="btn btn-primary btn-block" type="submit">Send for approval</button>
                        </form>
                    </details>
                @endif
            @endif
        </section>
    @endif

    <p class="auth-switch"><a href="{{ route('login') }}">Back to log in</a></p>
@endsection
