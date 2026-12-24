@extends('layouts.app')

@section('title', 'Home')

@section('content')
    <section class="hero">
        <div>
            <p class="eyebrow">Welcome back</p>
            <h2>{{ auth()->user()->name }}</h2>
            <p>Pick a template, add your details and download a ready image.</p>
        </div>
        <a class="btn btn-light" href="{{ route('templates') }}"><x-icon name="sparkle" :size="18" /> Start creating</a>
    </section>

    @if ($subscription)
        <a class="plan-strip is-active" href="{{ route('plans') }}">
            <x-icon name="crown" :size="20" />
            <span><strong>{{ $subscription->planLabel() }} plan</strong> · {{ $subscription->daysLeft() }} days left</span>
        </a>
    @else
        <a class="plan-strip" href="{{ route('plans') }}">
            <x-icon name="crown" :size="20" />
            <span><strong>No active plan.</strong> Subscribe to download HD images.</span>
        </a>
    @endif

    <section class="section">
        <div class="section-head">
            <h3>Categories</h3>
            <a href="{{ route('templates') }}">See all</a>
        </div>
        <div class="cat-grid">
            @foreach ($categories as $category)
                <a class="cat tone-{{ $category['tone'] }}" href="{{ route('templates') }}">
                    <span class="cat-icon"><x-icon :name="$category['icon']" /></span>
                    <span>{{ $category['label'] }}</span>
                </a>
            @endforeach
        </div>
    </section>

    <section class="section">
        <div class="section-head">
            <h3>Popular templates</h3>
        </div>
        <div class="tpl-grid">
            @foreach ($categories as $category)
                @include('partials.template-card', ['category' => $category])
            @endforeach
        </div>
    </section>
@endsection
