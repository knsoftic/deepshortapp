@extends('layouts.app')

@section('title', 'Home')

@section('content')
    <section class="hero">
        <div>
            <p class="eyebrow">{{ $site['home.eyebrow'] }}</p>
            <h2>{{ auth()->user()->name }}</h2>
            <p>{{ $site['home.text'] }}</p>
        </div>
        <a class="btn btn-light" href="{{ route('templates') }}"><x-icon name="sparkle" :size="18" /> {{ $site['home.button'] }}</a>
    </section>

    @if ($subscription)
        <a class="plan-strip is-active" href="{{ route('plans') }}">
            <x-icon name="crown" :size="20" />
            <span><strong>{{ $subscription->planLabel() }} plan</strong> · {{ $subscription->daysLeft() }} days left</span>
        </a>
    @elseif (! auth()->user()->isAdmin())
        <a class="plan-strip" href="{{ route('plans') }}">
            <x-icon name="crown" :size="20" />
            <span>{{ $site['home.no_plan'] }}</span>
        </a>
    @endif

    @if ($categories->isNotEmpty())
        <section class="section">
            <div class="section-head">
                <h3>{{ $site['home.categories_title'] }}</h3>
                <a href="{{ route('templates') }}">See all</a>
            </div>
            <div class="cat-grid">
                @foreach ($categories as $category)
                    <a class="cat tone-{{ $category->tone }}" href="{{ route('templates', ['category' => $category->slug]) }}">
                        <span class="cat-icon"><x-icon :name="$category->icon" /></span>
                        <span>{{ $category->name }}</span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    <section class="section">
        <div class="section-head">
            <h3>{{ $site['home.templates_title'] }}</h3>
            @if ($templates->isNotEmpty())<a href="{{ route('templates') }}">See all</a>@endif
        </div>
        @if ($templates->isEmpty())
            <p class="muted-note"><x-icon name="sparkle" :size="16" /> {{ $site['templates.empty'] }}</p>
        @else
            <div class="tpl-grid">
                @foreach ($templates as $template)
                    @include('partials.template-card', ['template' => $template])
                @endforeach
            </div>
        @endif
    </section>

    @if ($recentDesigns->isNotEmpty())
        <section class="section">
            <div class="section-head">
                <h3>{{ $site['home.designs_title'] }}</h3>
                <a href="{{ route('designs') }}">See all</a>
            </div>
            <div class="design-strip">
                @foreach ($recentDesigns as $design)
                    <a class="design-mini" href="{{ route('designs') }}#design-{{ $design->id }}" title="{{ $design->title }}">
                        <img src="{{ route('designs.image', $design) }}" alt="{{ $design->title }}" loading="lazy" draggable="false">
                    </a>
                @endforeach
            </div>
        </section>
    @endif
@endsection
