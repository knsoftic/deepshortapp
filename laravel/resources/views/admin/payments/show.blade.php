@extends('layouts.app')

@section('title', 'Payment '.$payment->reference)

@section('content')
    <a class="back-link" href="{{ route('admin.payments.index') }}"><x-icon name="arrow-left" :size="18" /> Payments</a>

    <div class="page-head">
        <div>
            <h2>Rs {{ number_format($payment->amount) }} · {{ $payment->plan_name }}</h2>
            <p><span class="pill {{ $payment->statusPill() }}">{{ $payment->statusLabel() }}</span> <span class="mono">{{ $payment->reference }}</span></p>
        </div>
    </div>

    @if ($duplicates->isNotEmpty())
        <p class="alert alert-danger"><x-icon name="alert" :size="18" /> This transaction ID was also used on
            @foreach ($duplicates as $dup)
                <a href="{{ route('admin.payments.show', $dup) }}">{{ $dup->reference }}</a> ({{ $dup->user?->name }}, {{ $dup->statusLabel() }}){{ $loop->last ? '.' : ',' }}
            @endforeach
            Check carefully before approving.
        </p>
    @endif
    @error('check')<p class="alert alert-danger">{{ $message }}</p>@enderror
    @error('note')<p class="alert alert-danger">{{ $message }}</p>@enderror

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head"><h3>Details</h3></div>
            <dl class="details">
                <dt>User</dt><dd>@if ($payment->user)<a href="{{ route('admin.users.show', $payment->user) }}">{{ $payment->user->name }}</a> · {{ \App\Support\Phone::display($payment->user->whatsapp) }}@else Deleted @endif</dd>
                <dt>Plan</dt><dd>{{ $payment->plan_name }}{{ $payment->plan ? ' · '.$payment->plan->lengthLabel() : '' }}</dd>
                <dt>Amount</dt><dd>Rs {{ number_format($payment->amount) }}</dd>
                <dt>Method</dt><dd>{{ $payment->isGateway() ? 'Gateway' : 'Sent by hand' }} · {{ $payment->channelLabel() }}</dd>
                <dt>Transaction ID</dt><dd class="mono">{{ $payment->transaction_id ?? '—' }}</dd>
                @if ($payment->sender_number)<dt>Paid from</dt><dd>{{ \App\Support\Phone::display($payment->sender_number) }}{{ $payment->sender_name ? ' · '.$payment->sender_name : '' }}</dd>@endif
                @if ($payment->gateway_order_id)<dt>Gateway order</dt><dd class="mono">{{ $payment->gateway_order_id }}</dd>@endif
                <dt>Created</dt><dd>{{ $payment->created_at->format('d M Y, h:i A') }} · {{ $payment->ip_address }}</dd>
                @if ($payment->paid_at)<dt>Paid</dt><dd>{{ $payment->paid_at->format('d M Y, h:i A') }}</dd>@endif
                @if ($payment->reviewer)<dt>Checked by</dt><dd>{{ $payment->reviewer->name }} · {{ $payment->reviewed_at?->diffForHumans() }}</dd>@endif
                @if ($payment->admin_note)<dt>Note</dt><dd>{{ $payment->admin_note }}</dd>@endif
                @if ($payment->subscription)<dt>Plan active until</dt><dd>{{ $payment->subscription->ends_at->format('d M Y, h:i A') }}</dd>@endif
                @if (isset($payment->meta['callback']))<dt>Gateway callback</dt><dd class="small">stat {{ $payment->meta['callback']['stat'] ?? '?' }}, Rs {{ number_format(($payment->meta['callback']['amount'] ?? 0) / 100, 2) }}, {{ $payment->meta['callback']['at'] ?? '' }}</dd>@endif
                @if (isset($payment->meta['confirm_error']))<dt>Confirm error</dt><dd class="small danger-text">{{ $payment->meta['confirm_error'] }}</dd>@endif
            </dl>
        </section>

        <section class="panel">
            <div class="panel-head"><h3>Screenshot</h3></div>
            <div class="panel-body">
                @if ($payment->proof_path)
                    <a href="{{ route('payments.proof', $payment) }}" target="_blank" rel="noopener"><img class="proof-full" src="{{ route('payments.proof', $payment) }}" alt="Payment screenshot"></a>
                @else
                    <p class="muted">{{ $payment->isGateway() ? 'Gateway payments have no screenshot.' : 'No screenshot was added.' }}</p>
                @endif
            </div>
        </section>
    </div>

    @if (! in_array($payment->status, ['paid', 'rejected'], true))
        <section class="panel">
            <div class="panel-head"><h3>Decision</h3></div>
            <div class="panel-body stack">
                @if ($payment->isGateway())
                    <form method="POST" action="{{ route('admin.payments.check', $payment) }}">
                        @csrf
                        <button class="btn btn-soft btn-sm" type="submit"><x-icon name="refresh" :size="16" /> Ask the gateway</button>
                    </form>
                @endif
                <form class="stack-sm" method="POST" action="{{ route('admin.payments.approve', $payment) }}" data-confirm="Approve Rs {{ number_format($payment->amount) }} and start the {{ $payment->plan_name }} plan for {{ $payment->user?->name }}?">
                    @csrf
                    <input class="input" name="note" maxlength="255" placeholder="Note (optional)">
                    <button class="btn btn-success" type="submit"><x-icon name="check" :size="18" /> Approve and start plan</button>
                </form>
                <form class="stack-sm" method="POST" action="{{ route('admin.payments.reject', $payment) }}">
                    @csrf
                    <input class="input" name="note" maxlength="255" placeholder="Reason, the user sees this (e.g. TID not found)" required>
                    <button class="btn btn-ghost danger-text" type="submit"><x-icon name="x" :size="18" /> Reject</button>
                </form>
            </div>
        </section>
    @endif

    @if ($history->isNotEmpty())
        <section class="panel">
            <div class="panel-head"><h3>Other payments by this user</h3></div>
            <ul class="list">
                @foreach ($history as $item)
                    <li>
                        <a class="grow" href="{{ route('admin.payments.show', $item) }}"><strong>Rs {{ number_format($item->amount) }} · {{ $item->plan_name }}</strong><small>{{ $item->created_at->format('d M Y') }} · {{ $item->channelLabel() }}</small></a>
                        <span class="pill {{ $item->statusPill() }}">{{ $item->statusLabel() }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection
