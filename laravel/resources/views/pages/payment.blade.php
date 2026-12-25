@extends('layouts.app')

@section('title', 'Payment')

@section('content')
    <a class="back-link" href="{{ route('plans') }}"><x-icon name="arrow-left" :size="18" /> Plans</a>

    @php
        $icon = ['paid' => 'check', 'review' => 'clock', 'pending' => 'wallet', 'rejected' => 'x', 'failed' => 'x'][$payment->status] ?? 'wallet';
    @endphp

    <div class="card payment-status is-{{ $payment->status }}">
        <span class="payment-status-icon"><x-icon :name="$icon" :size="28" /></span>
        <h2>{{ $payment->statusLabel() }}</h2>
        <p class="muted">
            @switch($payment->status)
                @case('paid') @if ($payment->isDeviceTransfer()) Device transfer paid. Your account was moved to the new device. @else Your {{ $payment->plan_name }} plan is active{{ $payment->subscription ? ' until '.$payment->subscription->ends_at->format('d M Y') : '' }}. @endif @break
                @case('review') We are checking your payment. {{ $payment->isDeviceTransfer() ? 'Your account moves to the new device as soon as it is approved.' : 'Your plan starts as soon as it is approved.' }} @break
                @case('pending') Finish paying on the payment page, then come back here. @break
                @default {{ $payment->admin_note ?: 'This payment did not go through.' }}
            @endswitch
        </p>

        @if ($payment->status === 'paid')
            <a class="btn btn-primary" href="{{ route('templates') }}"><x-icon name="sparkle" :size="18" /> Start creating</a>
        @elseif (in_array($payment->status, ['rejected', 'failed'], true) && $payment->plan)
            <a class="btn btn-primary" href="{{ route('checkout', $payment->plan) }}">Try again</a>
        @endif
    </div>

    @if ($payment->status === 'pending' && $payment->isGateway())
        <section class="panel">
            <div class="panel-body stack">
                @if ($payUrl)
                    <a class="btn btn-primary btn-block" href="{{ $payUrl }}" rel="noopener noreferrer" @if (session('pay_url')) data-auto-go @endif>
                        <x-icon name="external" :size="18" /> Continue to {{ $payment->channelLabel() }}
                    </a>
                @endif
                @error('check')<p class="alert alert-danger">{{ $message }}</p>@enderror
                <form method="POST" action="{{ route('payments.check', $payment) }}">
                    @csrf
                    <button class="btn btn-outline btn-block" type="submit"><x-icon name="refresh" :size="18" /> I have paid, check now</button>
                </form>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head"><h3>Paid but still waiting?</h3></div>
            <form class="panel-body stack" method="POST" action="{{ route('payments.transaction', $payment) }}">
                @csrf
                <p class="muted">Send the transaction ID (TID) from your {{ $payment->channelLabel() }} message and the payment is matched.</p>
                <div class="field">
                    <div class="field-control"><input name="transaction_id" value="{{ old('transaction_id', $payment->transaction_id) }}" maxlength="45" autocomplete="off" placeholder="Transaction ID" required></div>
                    @error('transaction_id')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <button class="btn btn-soft" type="submit">Send transaction ID</button>
            </form>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head"><h3>Details</h3></div>
        <dl class="details">
            <dt>Plan</dt><dd>{{ $payment->plan_name }}</dd>
            <dt>Amount</dt><dd>Rs {{ number_format($payment->amount) }}</dd>
            <dt>Paid with</dt><dd>{{ $payment->channelLabel() }}</dd>
            <dt>Order number</dt><dd class="mono">{{ $payment->reference }}</dd>
            @if ($payment->transaction_id)<dt>Transaction ID</dt><dd class="mono">{{ $payment->transaction_id }}</dd>@endif
            <dt>Date</dt><dd>{{ $payment->created_at->format('d M Y, h:i A') }}</dd>
        </dl>
        @if ($payment->proof_path)
            <div class="panel-body"><img class="proof-thumb" src="{{ route('payments.proof', $payment) }}" alt="Your payment screenshot"></div>
        @endif
    </section>
@endsection
