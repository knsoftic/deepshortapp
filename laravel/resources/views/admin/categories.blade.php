@extends('layouts.app')

@section('title', 'Categories')

@section('content')
    <div class="page-head">
        <div>
            <h2>Categories</h2>
            <p>Groups users browse by. Hidden categories also hide their templates.</p>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head"><h3><x-icon name="plus" :size="18" /> Add category</h3></div>
        <div class="cat-row">
            <form method="POST" action="{{ route('admin.categories.store') }}">
                @csrf
                <input class="input" name="name" placeholder="Name, e.g. Eid Mubarak" maxlength="60" required aria-label="Name">
                <select class="select" name="icon" aria-label="Icon">
                    @foreach ($icons as $icon)<option value="{{ $icon }}">{{ ucfirst($icon) }}</option>@endforeach
                </select>
                <select class="select" name="tone" aria-label="Colour">
                    @foreach ($tones as $tone)<option value="{{ $tone }}">{{ ucfirst($tone) }}</option>@endforeach
                </select>
                <input class="input" type="number" name="sort" value="{{ $categories->max('sort') + 1 }}" min="0" aria-label="Order">
                <label class="switch"><input type="checkbox" name="is_active" value="1" checked><span class="switch-track"></span> Visible</label>
                <button class="btn btn-primary btn-sm" type="submit">Add</button>
            </form>
            @if ($errors->any())<p class="field-error">{{ $errors->first() }}</p>@endif
        </div>
    </section>

    <section class="panel">
        <div class="panel-head"><h3><x-icon name="sparkle" :size="18" /> All categories</h3></div>
        @foreach ($categories as $category)
            <div class="cat-row">
                <div class="row">
                    <span class="cat-icon tone-{{ $category->tone }}"><x-icon :name="$category->icon" :size="20" /></span>
                    <strong>{{ $category->name }}</strong>
                    <span class="pill">{{ $category->templates_count }} {{ Str::plural('template', $category->templates_count) }}</span>
                    @unless ($category->is_active)<span class="pill pill-warning">Hidden</span>@endunless
                </div>
                <form method="POST" action="{{ route('admin.categories.update', $category) }}">
                    @csrf @method('PUT')
                    <input class="input" name="name" value="{{ $category->name }}" maxlength="60" required aria-label="Name">
                    <select class="select" name="icon" aria-label="Icon">
                        @foreach ($icons as $icon)<option value="{{ $icon }}" @selected($category->icon === $icon)>{{ ucfirst($icon) }}</option>@endforeach
                    </select>
                    <select class="select" name="tone" aria-label="Colour">
                        @foreach ($tones as $tone)<option value="{{ $tone }}" @selected($category->tone === $tone)>{{ ucfirst($tone) }}</option>@endforeach
                    </select>
                    <input class="input" type="number" name="sort" value="{{ $category->sort }}" min="0" aria-label="Order">
                    <label class="switch"><input type="checkbox" name="is_active" value="1" @checked($category->is_active)><span class="switch-track"></span> Visible</label>
                    <span class="row">
                        <button class="btn btn-soft btn-sm" type="submit">Save</button>
                        <button class="btn btn-ghost btn-sm danger-text" type="submit" form="del-cat-{{ $category->id }}" title="Delete"><x-icon name="trash" :size="16" /></button>
                    </span>
                </form>
                <form id="del-cat-{{ $category->id }}" method="POST" action="{{ route('admin.categories.destroy', $category) }}" data-confirm="Delete “{{ $category->name }}”? Its templates stay, without a category." hidden>
                    @csrf @method('DELETE')
                </form>
            </div>
        @endforeach
    </section>
@endsection
