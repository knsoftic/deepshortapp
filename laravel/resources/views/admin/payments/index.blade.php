@extends('layouts.app')

@section('title', 'Payments')

@section('content')
    <div class="page-head">
        <div>
            <h2>Payments</h2>
            <p>Every deposit: gateway payments confirm themselves, money sent by hand waits here for your approval.</p>
        </div>
        <a class="btn btn-soft btn-sm" href="{{ route('admin.payment-settings.edit') }}"><x-icon name="settings" :size="16" /> Payment settings</a>
    </div>

    <div class="stat-row">
        <div class="stat"><small>Today</small><strong>Rs {{ number_format($stats['today']) }}</strong></div>
        <div class="stat"><small>This month</small><strong>Rs {{ number_format($stats['month']) }}</strong></div>
        <div class="stat"><small>All time</small><strong>Rs {{ number_format($stats['total']) }}</strong></div>
        <div class="stat {{ ($counts['review'] ?? 0) ? 'is-alert' : '' }}"><small>Waiting for you</small><strong>{{ $counts['review'] ?? 0 }}</strong></div>
    </div>

    <form class="toolbar" method="GET">
        <label class="search grow">
            <x-icon name="search" :size="18" />
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Order number, TID, name or WhatsApp" aria-label="Search payments">
        </label>
        <input type="hidden" name="tab" value="{{ $tab }}">
    </form>

    <nav class="tabs" aria-label="Filter">
        @foreach (\App\Http\Controllers\Admin\PaymentController::TABS as $key => $label)
            @php $n = match ($key) { 'closed' => ($counts['rejected'] ?? 0) + ($counts['failed'] ?? 0), 'all' => null, default => $counts[$key] ?? 0 }; @endphp
            <a href="{{ route('admin.payments.index', array_filter(['tab' => $key, 'q' => $search])) }}" class="{{ $tab === $key ? 'is-active' : '' }}">{{ $label }}@if ($n) <span class="count">{{ $n }}</span>@endif</a>
        @endforeach
    </nav>

    @if ($payments->isEmpty())
        <div class="empty">
            <span class="empty-icon"><x-icon name="wallet" :size="32" /></span>
            <h3>{{ $tab === 'review' ? 'Nothing to approve' : 'No payments here' }}</h3>
        </div>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Date</th><th>User</th><th>Plan</th><th>Amount</th><th>Paid with</th><th>TID</th><th>Status</th><th></th></tr>
                </thead>
                <tbody>
                    @foreach ($payments as $payment)
                        <tr>
                            <td class="small">{{ $payment->created_at->format('d M, h:i A') }}</td>
                            <td>
                                @if ($payment->user)
                                    <a href="{{ route('admin.users.show', $payment->user) }}"><strong>{{ $payment->user->name }}</strong></a><br>
                                    <small class="muted">{{ \App\Support\Phone::display($payment->user->whatsapp) }}</small>
                                @endif
                            </td>
                            <td>{{ $payment->plan_name }}</td>
                            <td><strong>Rs {{ number_format($payment->amount) }}</strong></td>
                            <td class="small">{{ $payment->isGateway() ? 'Gateway · ' : 'Manual · ' }}{{ $payment->channelLabel() }}</td>
                            <td class="small mono">{{ $payment->transaction_id ?? '—' }}</td>
                            <td><span class="pill {{ $payment->statusPill() }}">{{ $payment->statusLabel() }}</span></td>
                            <td class="num"><a class="btn {{ $payment->status === 'review' ? 'btn-primary' : 'btn-soft' }} btn-xs" href="{{ route('admin.payments.show', $payment) }}">{{ $payment->status === 'review' ? 'Review' : 'Open' }}</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $payments->links() }}
    @endif
@endsection
