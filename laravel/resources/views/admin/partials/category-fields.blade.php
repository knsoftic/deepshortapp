@php
    $key = $category?->id ?? 'new';
    $tone = old('tone', $category?->tone ?? 'violet');
    $icon = old('icon', $category?->icon ?? 'sparkle');
    $image = $category?->imageUrl();
@endphp
<div class="cat-grid">
    <div class="cat-preview-wrap">
        <span class="cat-tile tone-{{ $tone }} {{ $image ? 'has-image' : '' }}" data-cat-preview>
            <span class="cat-tile-art">
                @if ($image)
                    <img src="{{ $image }}" alt="" data-cat-preview-img>
                @else
                    <img alt="" data-cat-preview-img hidden>
                @endif
                <span data-cat-preview-icon @if ($image) hidden @endif><x-icon :name="$icon" :size="30" /></span>
            </span>
            <strong data-cat-preview-name>{{ $category?->name ?? 'New category' }}</strong>
            <small data-cat-preview-sub>{{ $category?->subtitle }}</small>
        </span>
        <small class="muted">How users see it</small>
    </div>

    <div class="stack">
        <div class="grid-2">
            <label class="setting">
                <span class="setting-label">Name</span>
                <input class="input" name="name" value="{{ $category ? $category->name : '' }}" maxlength="60" required placeholder="e.g. Eid Mubarak" data-cat-name>
            </label>
            <label class="setting">
                <span class="setting-label">Short line <small class="muted">(optional)</small></span>
                <input class="input" name="subtitle" value="{{ $category?->subtitle }}" maxlength="80" placeholder="e.g. Wishes for your family" data-cat-sub>
            </label>
        </div>

        <div class="setting">
            <span class="setting-label">Picture or logo <small class="muted">(optional — replaces the icon)</small></span>
            <div class="row">
                <label class="btn btn-soft btn-sm cat-upload">
                    <x-icon name="upload" :size="16" /> {{ $image ? 'Change picture' : 'Upload picture' }}
                    <input type="file" name="image" accept="image/png,image/jpeg,image/webp" data-cat-file>
                </label>
                @if ($image)
                    <label class="switch"><input type="checkbox" name="remove_image" value="1" data-cat-remove><span class="switch-track"></span> Remove picture</label>
                @endif
            </div>
            <span class="setting-help">PNG, JPG or WEBP up to 4 MB. A square logo with a see-through background looks best. It is cleaned and resized on the server.</span>
        </div>

        <div class="setting">
            <span class="setting-label">Icon</span>
            <div class="icon-pick" role="radiogroup" aria-label="Icon">
                @foreach ($icons as $name)
                    <label class="icon-pick-item" title="{{ ucfirst($name) }}">
                        <input type="radio" name="icon" value="{{ $name }}" @checked($icon === $name) data-cat-icon>
                        <span><x-icon :name="$name" :size="18" /></span>
                    </label>
                @endforeach
            </div>
        </div>

        <div class="grid-2">
            <div class="setting">
                <span class="setting-label">Colour</span>
                <div class="tone-pick" role="radiogroup" aria-label="Colour">
                    @foreach ($tones as $name)
                        <label class="tone-pick-item tone-{{ $name }}" title="{{ ucfirst($name) }}">
                            <input type="radio" name="tone" value="{{ $name }}" @checked($tone === $name) data-cat-tone>
                            <span></span>
                        </label>
                    @endforeach
                </div>
            </div>
            <div class="row cat-small">
                <label class="setting">
                    <span class="setting-label">Order</span>
                    <input class="input" type="number" name="sort" value="{{ $nextSort }}" min="0" max="9999">
                </label>
                <label class="switch"><input type="checkbox" name="is_active" value="1" @checked($category ? $category->is_active : true)><span class="switch-track"></span> Visible to users</label>
            </div>
        </div>
    </div>
</div>
