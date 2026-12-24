@extends('layouts.app')

@section('title', 'Plans')

@section('content')
    <div class="card current-plan">
        @if ($subscription)
            <span class="pill pill-success">Active</span>
            <h2>{{ $subscription->planLabel() }} plan</h2>
            <p>Valid until <strong>{{ $subscription->ends_at->format('d M Y, h:i A') }}</strong> · {{ $subscription->daysLeft() }} days left</p>
        @else
            <span class="pill">Free</span>
            <h2>No active plan</h2>
            <p>Choose a plan below to unlock HD downloads without watermark.</p>
        @endif
    </div>

    <div class="plan-grid">
        @foreach ($plans as $key => $plan)
            <article class="card plan {{ $key === 'monthly' ? 'is-featured' : '' }}">
                @if ($key === 'monthly')<span class="plan-badge">Best value</span>@endif
                <h3>{{ $plan['label'] }}</h3>
                <p class="plan-days">{{ $plan['days'] }} days access</p>
                <ul class="checks">
                    <li><x-icon name="check" :size="18" /> All templates</li>
                    <li><x-icon name="check" :size="18" /> HD PNG downloads</li>
                    <li><x-icon name="check" :size="18" /> No watermark</li>
                    <li><x-icon name="check" :size="18" /> Locked to your device</li>
                </ul>
                <button type="button" class="btn {{ $key === 'monthly' ? 'btn-primary' : 'btn-outline' }} btn-block" disabled>Payment coming soon</button>
            </article>
        @endforeach
    </div>
@endsection
