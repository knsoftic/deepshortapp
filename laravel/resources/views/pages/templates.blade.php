@extends('layouts.app')

@section('title', $current?->name ?? \App\Support\Settings::word())

@section('content')
    <form class="search-bar" method="GET" action="{{ route('templates') }}" role="search">
        @if ($current)<input type="hidden" name="category" value="{{ $current->slug }}">@endif
        <x-icon name="search" :size="18" />
        <input type="search" name="q" value="{{ $search }}" placeholder="Search {{ \App\Support\Settings::word(null, true) }}" maxlength="60" aria-label="Search {{ \App\Support\Settings::word(null, true) }}">
    </form>

    @if ($categories->isNotEmpty())
        <nav class="chip-row cat-chips" aria-label="Categories">
            <a class="chip cat-chip {{ $current ? '' : 'is-active' }}" href="{{ route('templates', array_filter(['q' => $search])) }}"><span class="cat-chip-art"><x-icon name="grid" :size="15" /></span> All</a>
            @foreach ($categories as $category)
                @php($image = $category->imageUrl())
                <a class="chip cat-chip tone-{{ $category->tone }} {{ $current?->is($category) ? 'is-active' : '' }}" href="{{ route('templates', array_filter(['category' => $category->slug, 'q' => $search])) }}">
                    <span class="cat-chip-art {{ $image ? 'has-image' : '' }}">@if ($image)<img src="{{ $image }}" alt="" loading="lazy" draggable="false">@else<x-icon :name="$category->icon" :size="15" />@endif</span>
                    {{ $category->name }} <small>{{ $category->live_count }}</small>
                </a>
            @endforeach
        </nav>
        @if ($current && $current->subtitle)<p class="cat-lead">{{ $current->subtitle }}</p>@endif
    @endif

    @if ($templates->isEmpty())
        <div class="empty">
            <span class="empty-icon"><x-icon name="grid" :size="34" /></span>
            <h2>{{ $search !== '' ? 'Nothing found' : 'No '.\App\Support\Settings::word(null, true).' yet' }}</h2>
            <p>{{ $search !== '' ? 'Try another word or category.' : $site['templates.empty'] }}</p>
        </div>
    @else
        <div class="tpl-grid">
            @foreach ($templates as $template)
                @include('partials.template-card', ['template' => $template])
            @endforeach
        </div>
        {{ $templates->links() }}
    @endif

    <p class="muted-note"><x-icon name="shield" :size="16" /> {{ $site['templates.note'] }}</p>
@endsection
