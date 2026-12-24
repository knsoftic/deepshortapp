{{-- "See templates" button + popup listing the live templates a plan unlocks. --}}
@php $dialogId = 'plan-templates-'.$plan->id; @endphp
@if ($plan->templates->isNotEmpty())
    <button type="button" class="btn btn-soft btn-block" data-dialog-open="{{ $dialogId }}" aria-haspopup="dialog">
        <x-icon name="grid" :size="18" /> See {{ $plan->templates->count() }} {{ \App\Support\Settings::word($plan->templates->count(), true) }}
    </button>

    <dialog class="sheet-dialog" id="{{ $dialogId }}" aria-labelledby="{{ $dialogId }}-title">
        <div class="sheet-body">
            <div class="sheet-head">
                <h3 id="{{ $dialogId }}-title">{{ $plan->is_free ? 'Free '.\App\Support\Settings::word(null, true) : \App\Support\Settings::word().' in '.$plan->name }}</h3>
                <button type="button" class="icon-btn" data-dialog-close aria-label="Close"><x-icon name="x" :size="20" /></button>
            </div>
            <p class="muted">{{ $plan->is_free ? 'Everyone can make these, no plan needed.' : 'With the '.$plan->name.' plan you can make all of these.' }}</p>
            <ul class="plan-tpl-list">
                @foreach ($plan->templates as $template)
                    <li>
                        <a href="{{ route('studio.show', $template->slug) }}">
                            <img src="{{ route('templates.thumb', $template) }}?v={{ $template->version() }}" alt="" loading="lazy" draggable="false">
                            <span><strong>{{ $template->name }}</strong><small>{{ $template->category?->name ?? $template->width.'×'.$template->height }}</small></span>
                            <x-icon name="chevron-right" :size="18" />
                        </a>
                    </li>
                @endforeach
            </ul>
            @unless ($plan->is_free)
                <a class="btn btn-primary btn-block" href="{{ route('checkout', $plan) }}">Get {{ $plan->name }}</a>
            @endunless
        </div>
    </dialog>
@endif
