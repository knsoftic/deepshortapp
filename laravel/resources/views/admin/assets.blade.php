@extends('layouts.app')

@section('title', 'Assets')

@section('content')
    <div class="page-head">
        <div>
            <h2>Asset library</h2>
            <p>Images, fonts and videos for your templates. Files stay private on the server — users only ever get the finished image.</p>
        </div>
    </div>

    <nav class="tabs" aria-label="Asset type">
        @foreach (['image' => ['Images', 'image'], 'font' => ['Fonts', 'font'], 'video' => ['Videos', 'video']] as $key => [$label, $icon])
            <a href="{{ route('admin.assets.index', ['kind' => $key]) }}" class="{{ $kind === $key ? 'is-active' : '' }}">
                <x-icon :name="$icon" :size="16" /> {{ $label }} <small>{{ $counts[$key] ?? 0 }}</small>
            </a>
        @endforeach
    </nav>

    <form method="POST" action="{{ route('admin.assets.store') }}" enctype="multipart/form-data" data-upload-form>
        @csrf
        <label class="dropzone" data-dropzone>
            <input type="file" name="files[]" multiple
                   accept="{{ ['image' => 'image/png,image/jpeg,image/webp,image/gif', 'font' => '.ttf,.otf', 'video' => 'video/mp4,video/webm,video/quicktime'][$kind] }}">
            <x-icon name="upload" :size="30" />
            <strong>Drop files here or click to upload</strong>
            <span class="small">
                @if ($kind === 'image') PNG, JPG, WEBP or GIF · up to 40 MB · transparent PNGs work great for icons and stickers
                @elseif ($kind === 'font') TTF or OTF font files · they appear in the editor's font list (you can also press + next to Font in the editor)
                @else MP4 or WEBM · in the editor you pick the exact frame that goes into the image
                @endif
            </span>
        </label>
        @error('files')<p class="field-error">{{ $message }}</p>@enderror
        @error('files.*')<p class="field-error">{{ $message }}</p>@enderror
    </form>

    @if ($assets->isEmpty())
        <div class="empty">
            <span class="empty-icon"><x-icon :name="$kind === 'font' ? 'font' : ($kind === 'video' ? 'video' : 'image')" :size="32" /></span>
            <h3>No {{ $kind }}s yet</h3>
            <p>Upload files above to use them in the template editor.</p>
        </div>
    @else
        <div class="asset-grid">
            @foreach ($assets as $asset)
                <article class="asset">
                    <div class="asset-media {{ $asset->isFont() ? 'is-font' : '' }}">
                        @if ($asset->isImage())
                            <img src="{{ route('admin.assets.file', $asset) }}" alt="" loading="lazy">
                        @elseif ($asset->isFont())
                            <img src="{{ route('admin.assets.font', $asset) }}" alt="Font sample" loading="lazy">
                        @else
                            <video src="{{ route('admin.assets.file', $asset) }}" preload="metadata" muted controls></video>
                        @endif
                    </div>
                    <div class="asset-body">
                        <form method="POST" action="{{ route('admin.assets.update', $asset) }}">
                            @csrf @method('PUT')
                            <input class="input" name="name" value="{{ $asset->name }}" maxlength="120" aria-label="Name">
                            <button class="btn btn-ghost btn-xs" type="submit" title="Save name"><x-icon name="check" :size="15" /></button>
                        </form>
                        <div class="row-between">
                            <small>
                                @if ($asset->width) {{ $asset->width }}×{{ $asset->height }} · @endif
                                {{ number_format($asset->size / 1024, 0) }} KB
                            </small>
                            <form method="POST" action="{{ route('admin.assets.destroy', $asset) }}" class="inline-form" data-confirm="Delete “{{ $asset->name }}”? Templates using it will skip it.">
                                @csrf @method('DELETE')
                                <button class="btn btn-ghost btn-xs danger-text" type="submit" title="Delete"><x-icon name="trash" :size="15" /></button>
                            </form>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>

        {{ $assets->links() }}
    @endif
@endsection
