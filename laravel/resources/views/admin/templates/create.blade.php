@extends('layouts.app')

@section('title', 'New template')

@section('content')
    <div class="page-head">
        <div>
            <h2>New template</h2>
            <p>Pick a size — you can change everything later in the editor.</p>
        </div>
    </div>

    <form class="stack" method="POST" action="{{ route('admin.templates.store') }}">
        @csrf
        <section class="panel">
            <div class="panel-body">
                <div class="grid-2">
                    <label class="setting">
                        <span class="setting-label">Template name</span>
                        <input class="input" name="name" value="{{ old('name') }}" required maxlength="120" placeholder="e.g. Birthday wishes — gold" autofocus>
                        @error('name')<span class="field-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="setting">
                        <span class="setting-label">Category</span>
                        <select class="select" name="category_id">
                            <option value="">No category</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->id }}" @selected(old('category_id') == $category->id)>{{ $category->name }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head"><h3><x-icon name="square" :size="18" /> Canvas size (pixels)</h3></div>
            <div class="panel-body">
                @foreach (collect($sizes)->groupBy('group') as $group => $groupSizes)
                    <h4 class="size-group">{{ $group }}</h4>
                    <div class="size-grid">
                        @foreach ($groupSizes as $size)
                            @php
                                $scale = 56 / max($size['w'], $size['h']);
                                $bw = (int) round($size['w'] * $scale);
                                $bh = (int) round($size['h'] * $scale);
                            @endphp
                            <label class="size-option">
                                <input type="radio" name="preset" value="{{ $size['w'] }}x{{ $size['h'] }}" data-size-preset @checked($size === $sizes[0])>
                                <span class="size-card">
                                    <span class="shape-box"><svg width="{{ $bw }}" height="{{ $bh }}" class="shape" aria-hidden="true"></svg></span>
                                    <strong>{{ $size['label'] }}</strong>
                                    <small>{{ $size['w'] }} × {{ $size['h'] }}</small>
                                </span>
                            </label>
                        @endforeach
                    </div>
                @endforeach

                <div class="grid-2">
                    <label class="setting">
                        <span class="setting-label">Width</span>
                        <input class="input" type="number" name="width" min="16" max="4000" value="{{ old('width', $sizes[0]['w']) }}" required data-size-w>
                    </label>
                    <label class="setting">
                        <span class="setting-label">Height</span>
                        <input class="input" type="number" name="height" min="16" max="4000" value="{{ old('height', $sizes[0]['h']) }}" required data-size-h>
                    </label>
                </div>
                <label class="setting">
                    <span class="setting-label">Background colour</span>
                    <input class="input" type="color" name="background" value="{{ old('background', '#ffffff') }}">
                </label>
            </div>
        </section>

        <div class="row">
            <button class="btn btn-primary" type="submit"><x-icon name="wand" :size="18" /> Create & open editor</button>
            <a class="btn btn-ghost" href="{{ route('admin.templates.index') }}">Cancel</a>
        </div>
    </form>
@endsection
