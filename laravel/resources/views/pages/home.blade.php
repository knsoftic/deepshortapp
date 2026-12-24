@extends('layouts.app')

@section('title', 'Home')

@section('content')
    @php($me = auth()->user())

    <section class="greet">
        <div>
            <p class="greet-eyebrow">{{ $site['home.eyebrow'] }}</p>
            <h2 class="greet-name">{{ \Illuminate\Support\Str::before(trim($me->name), ' ') }}</h2>
        </div>
        <a class="avatar" href="{{ route('account') }}" aria-label="Account">{{ $me->initials() }}</a>
    </section>

    <form class="search-bar" method="GET" action="{{ route('templates') }}" role="search">
        <x-icon name="search" :size="20" />
        <input type="search" name="q" placeholder="Search {{ \App\Support\Settings::word(null, true) }}" aria-label="Search {{ \App\Support\Settings::word(null, true) }}" enterkeyhint="search">
    </form>

    @if ($categories->isNotEmpty())
        <div class="chip-row cat-chips" aria-label="{{ $site['home.categories_title'] }}">
            @foreach ($categories as $category)
                <a class="chip cat-chip tone-{{ $category->tone }}" href="{{ route('templates', ['category' => $category->slug]) }}">
                    <x-icon :name="$category->icon" :size="16" /> {{ $category->name }}
                </a>
            @endforeach
        </div>
    @endif

    <a class="start-card" href="{{ route('templates') }}">
        <span class="start-icon"><x-icon name="plus" :size="22" /></span>
        <span class="start-text">
            <strong>{{ $site['home.button'] }}</strong>
            <small>{{ $site['home.text'] }}</small>
        </span>
        <x-icon name="chevron-right" :size="20" />
    </a>

    @if ($subscription)
        <a class="plan-strip is-active" href="{{ route('plans') }}">
            <x-icon name="crown" :size="18" />
            <span><strong>{{ $subscription->planLabel() }} plan</strong> · {{ $subscription->daysLeft() }} days left</span>
        </a>
    @elseif (! $me->isAdmin())
        <a class="plan-strip" href="{{ route('plans') }}">
            <x-icon name="crown" :size="18" />
            <span>{{ $site['home.no_plan'] }}</span>
            <x-icon name="chevron-right" :size="18" />
        </a>
    @endif

    <section class="section">
        <div class="section-head">
            <h3>{{ $site['home.templates_title'] }}</h3>
            @if ($templates->isNotEmpty())<a href="{{ route('templates') }}">See all</a>@endif
        </div>
        @if ($templates->isEmpty())
            <p class="muted-note"><x-icon name="sparkle" :size="16" /> {{ $site['templates.empty'] }}</p>
        @else
            <div class="tpl-rail">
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
