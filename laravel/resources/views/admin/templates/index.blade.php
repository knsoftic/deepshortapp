@extends('layouts.app')

@section('title', 'Templates')

@section('content')
    <div class="page-head">
        <div>
            <h2>Templates</h2>
            <p>Main templates with their variants. Only <strong>Live</strong> ones are visible to users.</p>
        </div>
        <div class="row">
            <form method="POST" action="{{ route('admin.templates.import') }}" enctype="multipart/form-data" class="inline-form">
                @csrf
                <label class="btn btn-soft file-btn" title="Import a .zip or .json exported from Deep Shot">
                    <x-icon name="upload" :size="18" /> Import
                    <input type="file" name="package" accept=".zip,.json,application/zip,application/json" data-autosubmit>
                </label>
            </form>
            <a class="btn btn-soft" href="{{ route('admin.templates.export-all') }}" title="Download every template (with variants, images and fonts) as one .zip"><x-icon name="download" :size="18" /> Export all</a>
            <a class="btn btn-soft" href="{{ route('admin.templates.from-image') }}" title="Upload a design and get an editable template"><x-icon name="image" :size="18" /> From an image</a>
            <a class="btn btn-primary" href="{{ route('admin.templates.create') }}"><x-icon name="plus" :size="18" /> New template</a>
        </div>
    </div>

    @error('package')<div class="alert alert-error">{{ $message }}</div>@enderror
    @error('files')<div class="alert alert-error">{{ $message }}</div>@enderror

    <form class="toolbar" method="GET">
        <label class="search grow">
            <x-icon name="search" :size="18" />
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search templates" aria-label="Search templates">
        </label>
        <select class="select" name="category" aria-label="Category" data-autosubmit>
            <option value="">All categories</option>
            @foreach ($categories as $cat)
                <option value="{{ $cat->slug }}" @selected($category === $cat->slug)>{{ $cat->name }}</option>
            @endforeach
        </select>
        <select class="select" name="status" aria-label="Status" data-autosubmit>
            <option value="">Live & drafts</option>
            <option value="published" @selected($status === 'published')>Live only</option>
            <option value="draft" @selected($status === 'draft')>Drafts only</option>
        </select>
    </form>

    @if ($templates->isEmpty())
        <div class="empty">
            <span class="empty-icon"><x-icon name="wand" :size="32" /></span>
            <h3>{{ $search || $category || $status ? 'Nothing matches' : 'No templates yet' }}</h3>
            <p>Start with a size, then add text, images, icons and shapes in the editor.</p>
            <a class="btn btn-primary" href="{{ route('admin.templates.create') }}"><x-icon name="plus" :size="18" /> Create template</a>
        </div>
    @else
        <div class="atpl-grid">
            @foreach ($templates as $template)
                <article class="atpl">
                    <a class="tpl-thumb" href="{{ route('admin.templates.edit', $template) }}" aria-label="Edit {{ $template->name }}">
                        <img src="{{ route('admin.templates.thumb', $template) }}?v={{ $template->version() }}" alt="" loading="lazy">
                        <span class="pill {{ $template->isPublished() ? 'pill-success' : 'pill-warning' }}">{{ $template->isPublished() ? 'Live' : 'Draft' }}</span>
                    </a>
                    <div class="atpl-body">
                        <strong title="{{ $template->name }}">{{ $template->name }}</strong>
                        <div class="atpl-meta">
                            <span>{{ $template->category?->name ?? 'No category' }}</span> ·
                            <span>{{ $template->width }}×{{ $template->height }}</span> ·
                            <span>{{ count($template->layers ?? []) }} layers</span> ·
                            <span>{{ count($template->fields ?? []) }} inputs</span>
                        </div>

                        <div class="atpl-variants" aria-label="Variants">
                            @foreach ($template->variants as $variant)
                                <a href="{{ route('admin.templates.edit', $variant) }}" title="{{ $variant->name }} ({{ $variant->isPublished() ? 'Live' : 'Draft' }})">
                                    <img src="{{ route('admin.templates.thumb', $variant) }}?v={{ $variant->version() }}" alt="" loading="lazy">
                                </a>
                            @endforeach
                            <form method="POST" action="{{ route('admin.templates.variant', $template) }}" class="inline-form">
                                @csrf
                                <button class="atpl-variants-add btn btn-ghost btn-xs" type="submit" title="Add a variant"><x-icon name="plus" :size="15" /> Variant</button>
                            </form>
                        </div>

                        <div class="atpl-actions">
                            <a class="btn btn-soft btn-xs" href="{{ route('admin.templates.edit', $template) }}"><x-icon name="edit" :size="15" /> Edit</a>
                            <form method="POST" action="{{ route('admin.templates.publish', $template) }}" class="inline-form">
                                @csrf
                                <input type="hidden" name="live" value="{{ $template->isPublished() ? 0 : 1 }}">
                                <button class="btn btn-xs {{ $template->isPublished() ? 'btn-ghost' : 'btn-success' }}" type="submit">
                                    <x-icon :name="$template->isPublished() ? 'eye-off' : 'globe'" :size="15" /> {{ $template->isPublished() ? 'Unpublish' : 'Publish' }}
                                </button>
                            </form>
                            <a class="btn btn-ghost btn-xs" href="{{ route('admin.templates.export', $template) }}" title="Export (.zip with variants, images and fonts)"><x-icon name="download" :size="15" /></a>
                            <form method="POST" action="{{ route('admin.templates.duplicate', $template) }}" class="inline-form">
                                @csrf
                                <button class="btn btn-ghost btn-xs" type="submit" title="Duplicate"><x-icon name="copy" :size="15" /></button>
                            </form>
                            <form method="POST" action="{{ route('admin.templates.destroy', $template) }}" class="inline-form" data-confirm="Delete “{{ $template->name }}” and all its variants? This cannot be undone.">
                                @csrf @method('DELETE')
                                <button class="btn btn-ghost btn-xs danger-text" type="submit" title="Delete"><x-icon name="trash" :size="15" /></button>
                            </form>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>

        {{ $templates->links() }}
    @endif
@endsection
