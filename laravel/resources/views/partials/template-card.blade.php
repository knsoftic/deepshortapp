{{-- One live template in a grid. Only the rendered thumbnail is sent — never the layers. --}}
@php
    $locked = isset($unlocked) && is_array($unlocked) && ! in_array($template->id, $unlocked, true);
    $free = in_array($template->id, $freeIds ?? [], true);
@endphp
<a class="tpl {{ $locked ? 'is-locked' : '' }}" href="{{ route('studio.show', $template->slug) }}">
    <span class="tpl-thumb">
        <img src="{{ route('templates.thumb', $template) }}?v={{ $template->version() }}" alt="" loading="lazy" draggable="false">
        @if ($locked)
            <span class="tpl-lock" title="Unlock with a plan"><x-icon name="crown" :size="14" /> Premium</span>
        @elseif ($free)
            <span class="tpl-free">Free</span>
        @endif
        @if (($template->variants_count ?? 0) > 0)
            <span class="pill pill-primary">{{ $template->variants_count + 1 }} styles</span>
        @endif
    </span>
    <span class="tpl-meta">
        <strong>{{ $template->name }}</strong>
        <span class="tag">{{ $template->category?->name ?? $template->width.'×'.$template->height }}</span>
    </span>
</a>
