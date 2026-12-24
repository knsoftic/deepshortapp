@extends('layouts.app')

@section('title', $plan->exists ? $plan->name.' plan' : 'New plan')

@section('content')
    <a class="back-link" href="{{ route('admin.plans.index') }}"><x-icon name="arrow-left" :size="18" /> Plans</a>

    <form class="stack" method="POST" action="{{ $plan->exists ? route('admin.plans.update', $plan) : route('admin.plans.store') }}">
        @csrf
        @if ($plan->exists) @method('PUT') @endif

        <section class="panel">
            <div class="panel-head"><h3>{{ $plan->exists ? $plan->name : 'New plan' }}</h3>
                @if ($plan->is_free)<span class="pill">Given to every account, no payment</span>@endif
            </div>
            <div class="panel-body form-grid">
                <label class="setting">
                    <span class="setting-label">Name</span>
                    <input class="input" name="name" value="{{ old('name', $plan->name) }}" maxlength="60" required>
                </label>
                @unless ($plan->is_free)
                    <label class="setting">
                        <span class="setting-label">Price (Rs)</span>
                        <input class="input" type="number" name="price" min="0" step="1" value="{{ old('price', $plan->price) }}" required>
                    </label>
                    <label class="setting">
                        <span class="setting-label">Length (days)</span>
                        <input class="input" type="number" name="days" min="1" max="3650" value="{{ old('days', $plan->days) }}" required>
                        <span class="setting-help">7 = one week, 30 = one month.</span>
                    </label>
                @endunless
                <label class="setting">
                    <span class="setting-label">Order on the Plans page</span>
                    <input class="input" type="number" name="sort" min="0" max="999" value="{{ old('sort', $plan->sort) }}">
                </label>
                <label class="setting span-2">
                    <span class="setting-label">Features</span>
                    <textarea class="textarea" name="features" rows="4" maxlength="2000">{{ old('features', $plan->features) }}</textarea>
                    <span class="setting-help">One per line, shown with a tick on the Plans page.</span>
                </label>
                <div class="span-2 stack-sm">
                    @unless ($plan->is_free)
                        <label class="switch"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $plan->is_active))><span class="switch-track"></span> Show on the Plans page</label>
                    @endunless
                    <label class="switch"><input type="checkbox" name="watermark" value="1" @checked(old('watermark', $plan->watermark))><span class="switch-track"></span> Add a watermark to images made with this plan</label>
                </div>
                @if ($errors->any())<p class="field-error span-2">{{ $errors->first() }}</p>@endif
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h3>Templates in this plan</h3>
                <span class="muted small"><span data-count>{{ count($selected) }}</span> of {{ $templates->count() }} selected</span>
            </div>
            <div class="panel-body stack">
                <div class="toolbar">
                    <label class="search grow">
                        <x-icon name="search" :size="18" />
                        <input class="input" type="search" placeholder="Find a template" data-filter-input aria-label="Find a template">
                    </label>
                    <button class="btn btn-soft btn-sm" type="button" data-check-all>Select all</button>
                    <button class="btn btn-ghost btn-sm" type="button" data-check-none>Clear</button>
                </div>
                @if ($templates->isEmpty())
                    <p class="muted">No templates yet. Templates you create are added here.</p>
                @else
                    <div class="pick-grid" data-pick-list>
                        @foreach ($templates as $template)
                            <label class="pick" data-name="{{ Str::lower($template->name.' '.($template->category?->name ?? '')) }}">
                                <input type="checkbox" name="templates[]" value="{{ $template->id }}" @checked(in_array($template->id, old('templates', $selected)))>
                                <img src="{{ route('templates.thumb', $template) }}?v={{ $template->version() }}" alt="" loading="lazy">
                                <span class="pick-meta">
                                    <strong>{{ $template->name }}</strong>
                                    <small>{{ $template->category?->name ?? 'No category' }}@if ($template->status !== 'published') · draft @endif</small>
                                </span>
                            </label>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>

        <div class="save-bar">
            @if ($plan->exists && ! $plan->is_free)
                <button class="btn btn-ghost btn-sm danger-text" type="submit" form="delete-plan"><x-icon name="trash" :size="16" /> Delete</button>
            @else
                <span></span>
            @endif
            <button class="btn btn-primary btn-sm" type="submit"><x-icon name="save" :size="16" /> Save plan</button>
        </div>
    </form>

    @if ($plan->exists && ! $plan->is_free)
        <form id="delete-plan" method="POST" action="{{ route('admin.plans.destroy', $plan) }}" data-confirm="Delete the {{ $plan->name }} plan? If anyone bought it, it is hidden instead.">
            @csrf @method('DELETE')
        </form>
    @endif
@endsection
