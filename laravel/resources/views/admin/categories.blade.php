@extends('layouts.app')

@section('title', 'Categories')

@section('content')
    <div class="page-head">
        <div>
            <h2>Categories</h2>
            <p>Groups users browse by, shown as cards on the user's home screen. Give each one an icon and colour, or upload its own picture or logo. Hidden categories also hide their templates.</p>
        </div>
    </div>

    @if ($errors->any())<p class="alert alert-danger">{{ $errors->first() }}</p>@endif


    <section class="panel">
        <div class="panel-head"><h3><x-icon name="plus" :size="18" /> Add category</h3></div>
        <form class="panel-body cat-form" method="POST" action="{{ route('admin.categories.store') }}" enctype="multipart/form-data" data-cat-form>
            @csrf
            @include('admin.partials.category-fields', ['category' => null, 'icons' => $icons, 'tones' => $tones, 'nextSort' => $categories->max('sort') + 1])
            <div class="row"><button class="btn btn-primary" type="submit"><x-icon name="plus" :size="18" /> Add category</button></div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head"><h3><x-icon name="grid" :size="18" /> All categories <span class="muted">({{ $categories->count() }})</span></h3></div>
        @forelse ($categories as $category)
            <form class="panel-body cat-form cat-item" id="category-{{ $category->id }}" method="POST" action="{{ route('admin.categories.update', $category) }}" enctype="multipart/form-data" data-cat-form>
                @csrf @method('PUT')
                @include('admin.partials.category-fields', ['category' => $category, 'icons' => $icons, 'tones' => $tones, 'nextSort' => $category->sort])
                <div class="row">
                    <span class="pill">{{ $category->templates_count }} {{ Str::plural('template', $category->templates_count) }}</span>
                    @unless ($category->is_active)<span class="pill pill-warning">Hidden</span>@endunless
                    <span class="grow"></span>
                    <button class="btn btn-ghost btn-sm danger-text" type="submit" form="del-cat-{{ $category->id }}"><x-icon name="trash" :size="16" /> Delete</button>
                    <button class="btn btn-primary btn-sm" type="submit"><x-icon name="save" :size="16" /> Save</button>
                </div>
            </form>
            <form id="del-cat-{{ $category->id }}" method="POST" action="{{ route('admin.categories.destroy', $category) }}" data-confirm="Delete “{{ $category->name }}”? Its templates stay, without a category." hidden>
                @csrf @method('DELETE')
            </form>
        @empty
            <p class="panel-body muted">No categories yet.</p>
        @endforelse
    </section>
@endsection
