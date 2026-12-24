@extends('layouts.app')

@section('title', $current?->name ?? 'Templates')

@section('content')
    <form class="search-bar" method="GET" action="{{ route('templates') }}" role="search">
        @if ($current)<input type="hidden" name="category" value="{{ $current->slug }}">@endif
        <x-icon name="search" :size="18" />
        <input type="search" name="q" value="{{ $search }}" placeholder="Search templates" maxlength="60" aria-label="Search templates">
    </form>

    @if ($categories->isNotEmpty())
        <nav class="chip-row" aria-label="Categories">
            <a class="chip {{ $current ? '' : 'is-active' }}" href="{{ route('templates', array_filter(['q' => $search])) }}">All</a>
            @foreach ($categories as $category)
                <a class="chip {{ $current?->is($category) ? 'is-active' : '' }}" href="{{ route('templates', array_filter(['category' => $category->slug, 'q' => $search])) }}">{{ $category->name }}</a>
            @endforeach
        </nav>
    @endif

    @if ($templates->isEmpty())
        <div class="empty">
            <span class="empty-icon"><x-icon name="grid" :size="34" /></span>
            <h2>{{ $search !== '' ? 'Nothing found' : 'No templates yet' }}</h2>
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
