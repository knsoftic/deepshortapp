@extends('layouts.app')

@section('title', 'Details · '.$template->name)

@section('content')
    <div class="page-head">
        <div>
            <h2>Template details</h2>
            <p>Change the name, category, description, who can use it and its variants. To change the design itself, open the editor.</p>
        </div>
        <div class="row">
            <a class="btn btn-ghost" href="{{ route('admin.templates.index') }}"><x-icon name="arrow-left" :size="18" /> Templates</a>
            <a class="btn btn-primary" href="{{ route('admin.templates.edit', $template) }}"><x-icon name="edit" :size="18" /> Open editor</a>
        </div>
    </div>

    @if ($errors->any())<p class="alert alert-danger">{{ $errors->first() }}</p>@endif

    <form id="details" class="stack" method="POST" action="{{ route('admin.templates.details.save', $template) }}" data-unsaved>
        @csrf @method('PUT')

        <section class="panel">
            <div class="panel-head"><h3><x-icon name="settings" :size="18" /> Template</h3>
                <span class="pill {{ $template->isPublished() ? 'pill-success' : 'pill-warning' }}">{{ $template->isPublished() ? 'Live' : 'Draft' }}</span>
            </div>
            <div class="panel-body tpl-details">
                <a class="tpl-details-thumb" href="{{ route('admin.templates.edit', $template) }}" title="Open in the editor">
                    <img src="{{ route('admin.templates.thumb', $template) }}?v={{ $template->version() }}" alt="">
                </a>
                <div class="stack">
                    <div class="grid-2">
                        <label class="setting">
                            <span class="setting-label">Name</span>
                            <input class="input" name="name" value="{{ old('name', $template->name) }}" required maxlength="120">
                            <span class="setting-help">No two templates can share a name.</span>
                        </label>
                        <label class="setting">
                            <span class="setting-label">Category</span>
                            <select class="select" name="category_id">
                                <option value="">No category</option>
                                @foreach ($categories as $category)
                                    <option value="{{ $category->id }}" @selected((string) old('category_id', $template->category_id) === (string) $category->id)>{{ $category->name }}</option>
                                @endforeach
                            </select>
                            <span class="setting-help">Its variants use the same category.</span>
                        </label>
                    </div>
                    <label class="setting">
                        <span class="setting-label">Description <small class="muted">(optional)</small></span>
                        <textarea class="input" name="description" rows="2" maxlength="255" placeholder="A short line about this template">{{ old('description', $template->description) }}</textarea>
                    </label>
                    <div class="grid-2">
                        <label class="setting">
                            <span class="setting-label">Who can see it</span>
                            <select class="select" name="status">
                                <option value="published" @selected(old('status', $template->status) === 'published')>Live — users can use it</option>
                                <option value="draft" @selected(old('status', $template->status) === 'draft')>Draft — hidden from users</option>
                            </select>
                        </label>
                        <div class="setting">
                            <span class="setting-label">“Show 6 options” button</span>
                            <input type="hidden" name="options_shown" value="1">
                            <input type="hidden" name="show_options" value="0">
                            <label class="switch">
                                <input type="checkbox" name="show_options" value="1" @checked(old('show_options', $template->show_options ? '1' : '0') === '1')>
                                <span class="switch-track"></span> Users can see 6 random versions and pick one
                            </label>
                            <span class="setting-help">Only shows when the template has a random input (number, name, time, mobile, pick).</span>
                        </div>
                        <div class="setting">
                            <span class="setting-label">About</span>
                            <span class="muted small">{{ $template->width }} × {{ $template->height }} px · {{ count($template->layers ?? []) }} layers · {{ count($template->fields ?? []) }} inputs · link name <code>{{ $template->slug }}</code> · changed {{ $template->updated_at?->diffForHumans() }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head"><h3><x-icon name="crown" :size="18" /> Plans that include it</h3></div>
            <div class="panel-body">
                <input type="hidden" name="plans_shown" value="1">
                @php $picked = array_map('intval', old('plans', $selectedPlans)); @endphp
                @if ($plans->isEmpty())
                    <p class="muted">No plans yet.</p>
                @else
                    <div class="plan-checks">
                        @foreach ($plans as $plan)
                            <label class="plan-check">
                                <input type="checkbox" name="plans[]" value="{{ $plan->id }}" @checked(in_array($plan->id, $picked, true))>
                                <span>{{ $plan->name }} @if ($plan->is_free)<small class="muted">(free)</small>@endif @unless ($plan->is_active)<small class="muted">(off)</small>@endunless</span>
                            </label>
                        @endforeach
                    </div>
                    <p class="setting-help">Users on a ticked plan can use this template and all its variants.</p>
                @endif
            </div>
        </section>

        <section class="panel" id="variants">
            <div class="panel-head"><h3><x-icon name="layers" :size="18" /> Variants <span class="muted">({{ $variants->count() }})</span></h3>
                <button class="btn btn-soft btn-sm" type="submit" form="variant-new"><x-icon name="plus" :size="16" /> New variant</button>
            </div>
            @if ($variants->isEmpty())
                <p class="panel-body muted">No variants yet. A variant is another style of the same template (other colours or layout, same inputs). Users choose the one they like.</p>
            @else
                <p class="panel-body muted small variant-note">Other styles of this template. Users see them in this order. Rename them, hide or show them, move them up or down, or delete the ones you no longer need.</p>
                <ul class="list variant-list">
                    @foreach ($variants as $i => $variant)
                        <li id="variant-{{ $variant->id }}" class="variant-row">
                            <a class="variant-thumb" href="{{ route('admin.templates.edit', $variant) }}" title="Open in the editor">
                                <img src="{{ route('admin.templates.thumb', $variant) }}?v={{ $variant->version() }}" alt="" loading="lazy">
                            </a>
                            <div class="variant-fields">
                                <input class="input" name="variants[{{ $variant->id }}][name]" value="{{ old('variants.'.$variant->id.'.name', $variant->name) }}" required maxlength="120" aria-label="Name of variant {{ $i + 1 }}">
                                <input class="input input-sm" name="variants[{{ $variant->id }}][description]" value="{{ old('variants.'.$variant->id.'.description', $variant->description) }}" maxlength="255" placeholder="Description (optional)" aria-label="Description of variant {{ $i + 1 }}">
                            </div>
                            <select class="select variant-status" name="variants[{{ $variant->id }}][status]" aria-label="Who can see variant {{ $i + 1 }}">
                                <option value="published" @selected(old('variants.'.$variant->id.'.status', $variant->status) === 'published')>Live</option>
                                <option value="draft" @selected(old('variants.'.$variant->id.'.status', $variant->status) === 'draft')>Draft</option>
                            </select>
                            <div class="variant-actions">
                                <button class="btn btn-ghost btn-xs" type="submit" form="move-{{ $variant->id }}" name="direction" value="up" title="Move up" aria-label="Move up" @disabled($loop->first)><x-icon name="chevron-up" :size="16" /></button>
                                <button class="btn btn-ghost btn-xs" type="submit" form="move-{{ $variant->id }}" name="direction" value="down" title="Move down" aria-label="Move down" @disabled($loop->last)><x-icon name="chevron-down" :size="16" /></button>
                                <a class="btn btn-soft btn-xs" href="{{ route('admin.templates.edit', $variant) }}" title="Edit the design"><x-icon name="edit" :size="15" /> Edit</a>
                                <button class="btn btn-ghost btn-xs" type="submit" form="copy-{{ $variant->id }}" title="Copy as a new variant" aria-label="Copy as a new variant"><x-icon name="copy" :size="15" /></button>
                                <button class="btn btn-ghost btn-xs danger-text" type="submit" form="delete-{{ $variant->id }}" title="Delete this variant" aria-label="Delete this variant"><x-icon name="trash" :size="15" /></button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <div class="row details-save">
            <button class="btn btn-primary" type="submit"><x-icon name="save" :size="18" /> Save details</button>
            <a class="btn btn-ghost" href="{{ route('admin.templates.index') }}">Cancel</a>
        </div>
    </form>

    <section class="panel danger-zone">
        <div class="panel-body row">
            <div class="grow">
                <strong>Delete this template</strong>
                <p class="muted small">Deletes “{{ $template->name }}” and {{ $variants->count() === 1 ? 'its variant' : 'all '.$variants->count().' variants' }}. This cannot be undone. Export it first if you may want it back.</p>
            </div>
            <a class="btn btn-soft btn-sm" href="{{ route('admin.templates.export', $template) }}"><x-icon name="download" :size="16" /> Export</a>
            <form method="POST" action="{{ route('admin.templates.destroy', $template) }}" class="inline-form" data-confirm="Delete “{{ $template->name }}” and all its variants? This cannot be undone.">
                @csrf @method('DELETE')
                <button class="btn btn-danger btn-sm" type="submit"><x-icon name="trash" :size="16" /> Delete template</button>
            </form>
        </div>
    </section>

    {{-- Forms used by the buttons in the variant rows (forms cannot sit inside the details form) --}}
    <form id="variant-new" method="POST" action="{{ route('admin.templates.variant', $template) }}" hidden>@csrf</form>
    @foreach ($variants as $variant)
        <form id="move-{{ $variant->id }}" method="POST" action="{{ route('admin.templates.move', $variant) }}" hidden>@csrf</form>
        <form id="copy-{{ $variant->id }}" method="POST" action="{{ route('admin.templates.variant', $variant) }}" hidden>@csrf</form>
        <form id="delete-{{ $variant->id }}" method="POST" action="{{ route('admin.templates.destroy', $variant) }}" data-confirm="Delete the variant “{{ $variant->name }}”? This cannot be undone." hidden>@csrf @method('DELETE')</form>
    @endforeach
@endsection
