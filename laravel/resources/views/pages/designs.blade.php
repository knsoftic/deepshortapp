@extends('layouts.app')

@section('title', 'My Designs')

@section('content')
    @if ($designs->isEmpty())
        <div class="empty">
            <span class="empty-icon"><x-icon name="image" :size="34" /></span>
            <h2>{{ $site['designs.empty_title'] }}</h2>
            <p>{{ $site['designs.empty_text'] }}</p>
            <a class="btn btn-primary" href="{{ route('templates') }}"><x-icon name="plus" :size="18" /> Create your first design</a>
        </div>
    @else
        <div class="design-grid">
            @foreach ($designs as $design)
                <article class="design-card" id="design-{{ $design->id }}">
                    <a class="design-img" href="{{ route('designs.image', $design) }}" target="_blank" rel="noopener">
                        <img src="{{ route('designs.image', $design) }}" alt="{{ $design->title }}" loading="lazy" draggable="false">
                        @if ($design->watermarked)<span class="pill pill-warning">Watermark</span>@endif
                    </a>
                    <div class="design-body">
                        <strong>{{ $design->title }}</strong>
                        <small>{{ $design->created_at->format('d M Y, h:i A') }} · {{ $design->width }}×{{ $design->height }} · {{ strtoupper(pathinfo($design->path, PATHINFO_EXTENSION)) }}</small>
                    </div>
                    <div class="design-actions">
                        <a class="btn btn-soft btn-sm" href="{{ route('designs.download', $design) }}"><x-icon name="download" :size="16" /> Download</a>
                        @if ($design->template && $design->template->isPublished())
                            <a class="btn btn-ghost btn-sm" href="{{ route('studio.show', $design->template->root()->slug) }}{{ $design->template->parent_id ? '?v='.$design->template->slug : '' }}" title="Make another"><x-icon name="plus" :size="16" /></a>
                        @endif
                        <form method="POST" action="{{ route('designs.destroy', $design) }}" class="inline-form" data-confirm="Delete this design? This cannot be undone.">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-ghost btn-sm danger-text" title="Delete"><x-icon name="trash" :size="16" /></button>
                        </form>
                    </div>
                </article>
            @endforeach
        </div>
        {{ $designs->links() }}
    @endif
@endsection
