{{-- One live template in a grid. Only the rendered thumbnail is sent — never the layers. --}}
<a class="tpl" href="{{ route('studio.show', $template->slug) }}">
    <span class="tpl-thumb">
        <img src="{{ route('templates.thumb', $template) }}?v={{ $template->version() }}" alt="" loading="lazy" draggable="false">
        @if (($template->variants_count ?? 0) > 0)
            <span class="pill pill-primary">{{ $template->variants_count + 1 }} styles</span>
        @endif
    </span>
    <span class="tpl-meta">
        <strong>{{ $template->name }}</strong>
        <span class="tag">{{ $template->category?->name ?? $template->width.'×'.$template->height }}</span>
    </span>
</a>
