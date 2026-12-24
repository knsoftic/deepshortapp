{{-- Placeholder card until real templates are rendered server-side. --}}
<article class="tpl tone-{{ $category['tone'] }}">
    <div class="tpl-art">
        <x-icon :name="$category['icon']" :size="34" />
    </div>
    <div class="tpl-meta">
        <strong>{{ $category['label'] }}</strong>
        <span class="tag">Coming soon</span>
    </div>
</article>
