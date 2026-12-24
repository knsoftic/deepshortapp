@extends('layouts.app')

@section('title', 'Plans')

@section('content')
    <div class="card current-plan">
        @if ($subscription)
            <span class="pill pill-success">Active</span>
            <h2>{{ $subscription->planLabel() }} plan</h2>
            <p>Valid until <strong>{{ $subscription->ends_at->format('d M Y, h:i A') }}</strong> · {{ $subscription->daysLeft() }} days left</p>
        @else
            <span class="pill">{{ $freePlan?->name ?? 'Free' }}</span>
            <h2>You are on the free plan</h2>
            <p>{{ $site['plans.intro'] }}</p>
        @endif
    </div>

    @if ($plans->isEmpty())
        <div class="empty">
            <span class="empty-icon"><x-icon name="crown" :size="32" /></span>
            <h3>No plans yet</h3>
            <p>{{ $site['plans.payment_note'] }}</p>
        </div>
    @else
        <div class="plan-grid">
            @foreach ($plans as $plan)
                @php $featured = $loop->last && $plans->count() > 1; @endphp
                <article class="card plan {{ $featured ? 'is-featured' : '' }}">
                    @if ($featured)<span class="plan-badge">Best value</span>@endif
                    <h3>{{ $plan->name }}</h3>
                    <p class="plan-price"><strong>{{ $plan->priceLabel() }}</strong> <span>/ {{ $plan->lengthLabel() }}</span></p>
                    <ul class="checks">
                        <li><x-icon name="check" :size="18" /> {{ $plan->templates_count }} {{ \App\Support\Settings::word($plan->templates_count, true) }}</li>
                        @foreach ($plan->featureList() as $feature)
                            <li><x-icon name="check" :size="18" /> {{ $feature }}</li>
                        @endforeach
                    </ul>
                    @include('partials.plan-templates', ['plan' => $plan])
                    <a class="btn {{ $featured ? 'btn-primary' : 'btn-outline' }} btn-block" href="{{ route('checkout', $plan) }}">
                        {{ $subscription && $subscription->plan_id === $plan->id ? 'Add more days' : 'Get '.$plan->name }}
                    </a>
                </article>
            @endforeach
        </div>
    @endif

    @if ($freePlan)
        <div class="free-templates">
            <p class="muted-note"><x-icon name="sparkle" :size="16" /> {{ $freePlan->templates_count }} {{ \App\Support\Settings::word($freePlan->templates_count, true) }} are free for everyone{{ $freePlan->watermark ? ', with a small watermark' : '' }}.</p>
            @include('partials.plan-templates', ['plan' => $freePlan])
        </div>
    @endif

    @if ($payments->isNotEmpty())
        <section class="panel">
            <div class="panel-head"><h3><x-icon name="wallet" :size="18" /> Your payments</h3></div>
            <ul class="list">
                @foreach ($payments as $payment)
                    <li>
                        <a class="grow" href="{{ route('payments.show', $payment) }}">
                            <strong>{{ $payment->plan_name }} · Rs {{ number_format($payment->amount) }}</strong>
                            <small>{{ $payment->channelLabel() }} · {{ $payment->created_at->format('d M Y, h:i A') }}</small>
                        </a>
                        <span class="pill {{ $payment->statusPill() }}">{{ $payment->statusLabel() }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection
