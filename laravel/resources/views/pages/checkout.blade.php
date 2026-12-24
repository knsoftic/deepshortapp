@extends('layouts.app')

@section('title', 'Get '.$plan->name)

@section('content')
    <a class="back-link" href="{{ route('plans') }}"><x-icon name="arrow-left" :size="18" /> Plans</a>

    <div class="card checkout-summary">
        <span class="start-icon"><x-icon name="crown" :size="22" /></span>
        <div class="grow">
            <h2>{{ $plan->name }} plan</h2>
            <p class="muted">{{ $plan->lengthLabel() }} · starts as soon as the payment is confirmed</p>
        </div>
        <strong class="checkout-price">{{ $plan->priceLabel() }}</strong>
    </div>

    @if (empty($gateway) && empty($accounts))
        <div class="panel">
            <div class="panel-body stack">
                <p>{{ $site['plans.payment_note'] }}</p>
                @if ($site['support.contact'] ?? '')
                    <p><strong>Support:</strong> {{ $site['support.contact'] }}</p>
                @endif
            </div>
        </div>
    @endif

    @if (! empty($gateway))
        <section class="panel">
            <div class="panel-head"><h3><x-icon name="wallet" :size="18" /> Pay now</h3></div>
            <div class="panel-body stack">
                <p class="muted">You will go to a secure payment page, pay there, and your plan turns on by itself.</p>
                @error('method')<p class="alert alert-danger">{{ $message }}</p>@enderror
                <form method="POST" action="{{ route('checkout.gateway', $plan) }}" class="pay-methods">
                    @csrf
                    @foreach ($gateway as $code => $label)
                        <button class="pay-method" type="submit" name="method" value="{{ $code }}">
                            <span class="pay-method-mark pay-{{ Str::slug($label) }}">{{ Str::substr($label, 0, 1) }}</span>
                            <span class="grow"><strong>{{ $label }}</strong><small>Rs {{ number_format($plan->price) }}</small></span>
                            <x-icon name="chevron-right" :size="18" />
                        </button>
                    @endforeach
                </form>
            </div>
        </section>
    @endif

    @if (! empty($accounts))
        <section class="panel">
            <div class="panel-head"><h3><x-icon name="upload" :size="18" /> {{ empty($gateway) ? 'How to pay' : 'Or send money yourself' }}</h3></div>
            <div class="panel-body stack">
                <ol class="steps">
                    <li>Send <strong>Rs {{ number_format($plan->price) }}</strong> to one of these accounts.</li>
                    <li>Fill in the transaction ID (TID) from your payment message{{ $proofRequired ? ' and add a screenshot' : '' }}.</li>
                    <li>We check it and your plan starts. You can follow it on the Plans page.</li>
                </ol>
                @if ($instructions)<p class="muted pre-line">{{ $instructions }}</p>@endif

                <form class="stack" method="POST" action="{{ route('checkout.manual', $plan) }}" enctype="multipart/form-data">
                    @csrf
                    <div class="account-list" role="radiogroup" aria-label="Account you paid to">
                        @foreach ($accounts as $i => $account)
                            <label class="account-option">
                                <input type="radio" name="account" value="{{ $i }}" @checked((string) old('account', '0') === (string) $i) required>
                                <span class="account-card">
                                    <span class="grow">
                                        <small>{{ $account['method'] }}</small>
                                        <strong class="account-number">{{ $account['number'] }}</strong>
                                        <small>{{ $account['title'] }}</small>
                                    </span>
                                    <button class="btn btn-soft btn-xs" type="button" data-copy="{{ $account['number'] }}"><x-icon name="copy" :size="14" /> Copy</button>
                                </span>
                            </label>
                        @endforeach
                    </div>
                    @error('account')<p class="field-error">{{ $message }}</p>@enderror

                    <div class="field">
                        <label class="field-label" for="tid">Transaction ID (TID)</label>
                        <div class="field-control"><input id="tid" name="transaction_id" value="{{ old('transaction_id') }}" maxlength="45" autocomplete="off" placeholder="e.g. 41234567890" required></div>
                        @error('transaction_id')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label class="field-label" for="sender">Number you paid from</label>
                        <div class="field-control"><input id="sender" type="tel" inputmode="tel" name="sender_number" value="{{ old('sender_number') }}" maxlength="25" placeholder="03xx xxxxxxx" required></div>
                        @error('sender_number')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label class="field-label" for="sender-name">Account name <small class="muted">(optional)</small></label>
                        <div class="field-control"><input id="sender-name" name="sender_name" value="{{ old('sender_name') }}" maxlength="80" autocomplete="name"></div>
                    </div>
                    <div class="field">
                        <span class="field-label">Payment screenshot @unless ($proofRequired)<small class="muted">(optional)</small>@endunless</span>
                        <label class="photo-pick" for="proof">
                            <span class="photo-pick-img" data-proof-thumb><x-icon name="image" :size="26" /></span>
                            <span>
                                <strong data-proof-label>Choose screenshot</strong>
                                <small>JPG, PNG or WebP · up to 8 MB</small>
                            </span>
                        </label>
                        <input id="proof" class="visually-hidden" type="file" name="proof" accept="image/jpeg,image/png,image/webp" data-proof-input @required($proofRequired)>
                        @error('proof')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <button class="btn btn-primary btn-block" type="submit"><x-icon name="check" :size="18" /> Send for approval</button>
                </form>
            </div>
        </section>
    @endif
@endsection
