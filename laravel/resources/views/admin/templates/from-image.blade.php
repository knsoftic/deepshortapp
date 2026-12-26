@extends('layouts.app')

@section('title', 'Template from an image')

@push('scripts')
    <script src="{{ asset('vendor/tesseract/tesseract.min.js') }}" defer></script>
    <script src="@asset('assets/js/ocr.js')" defer></script>
@endpush

@section('content')
    <div class="page-head">
        <div>
            <h2>Template from an image</h2>
            <p>Upload a design (an app screenshot, a card, a poster). Deep Shot finds the text, hides the old words and puts editable text in the same place, size and colour — in the same font: each line is compared letter by letter with 1,900+ free Google Fonts (downloaded when first needed) and the fonts you uploaded. Paid fonts (e.g. Calibri, Helvetica) get their closest free twin; upload the font file for an exact match.</p>
        </div>
    </div>

    <div class="alert alert-warning">
        <x-icon name="shield" :size="18" />
        <div>
            <strong>Only import designs you own or have the rights to use.</strong>
            Do not import real bank or wallet receipts, payment slips, ID cards or other official documents, or other people's private chats.
        </div>
    </div>

    <form class="stack" method="POST" action="{{ route('admin.templates.from-image.store') }}" enctype="multipart/form-data" data-busy-form>
        @csrf
        <section class="panel">
            <div class="panel-body">
                <label class="setting">
                    <span class="setting-label">Design image</span>
                    <input class="input" type="file" name="image" accept="image/png,image/jpeg,image/webp" required data-image-input>
                    <span class="setting-help">PNG, JPG or WEBP, up to {{ $maxMb }} MB. The template gets the image's exact size (largest side up to 4000 px).</span>
                    @error('image')<span class="field-error">{{ $message }}</span>@enderror
                </label>
                <img class="import-preview" alt="" hidden data-image-preview>

                <div class="grid-2">
                    <label class="setting">
                        <span class="setting-label">Template name</span>
                        <input class="input" name="name" value="{{ old('name') }}" required maxlength="120" placeholder="e.g. Birthday card — peach" data-image-name>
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

                <label class="switch import-option">
                    <input type="checkbox" name="read_words" value="1" @checked($canRead && old('read_words', true)) @disabled(! $canRead)>
                    <span class="switch-track"></span>
                    <span>
                        <strong>Read the words with AI</strong>
                        @if ($canRead)
                            <small>{{ $aiLabel }}. The real words are typed in for you, and icons are not mistaken for text.</small>
                        @else
                            <small>Off until an AI key is added in <a href="{{ route('admin.ai-settings.edit') }}">AI settings</a>. Without it each text gets a placeholder ("Text 1"…) to type over.</small>
                        @endif
                    </span>
                </label>

                <label class="switch import-option">
                    <input type="checkbox" name="read_offline" value="1" data-ocr-toggle data-ocr-base="{{ rtrim(asset('vendor/tesseract'), '/') }}" @checked(! $canRead && old('read_offline', true))>
                    <span class="switch-track"></span>
                    <span>
                        <strong>Read the words offline (free)</strong>
                        <small>Reads English words right in this browser, no AI or key needed. The first time it loads about 7 MB. Less exact than AI, so check the words afterwards.</small>
                    </span>
                </label>
                <input type="hidden" name="offline_words" data-ocr-result>
                <p class="setting-help" data-ocr-status hidden></p>

                <label class="switch import-option">
                    <input type="checkbox" name="rights" value="1" required @checked(old('rights'))>
                    <span class="switch-track"></span>
                    <span><strong>I own this design or have the rights to use it.</strong></span>
                </label>
                @error('rights')<span class="field-error">{{ $message }}</span>@enderror
            </div>
        </section>

        <div class="row">
            <button class="btn btn-primary" type="submit" data-busy-label="Reading the design…"><x-icon name="wand" :size="18" /> Build template</button>
            <a class="btn btn-ghost" href="{{ route('admin.templates.index') }}">Cancel</a>
        </div>
    </form>
@endsection
