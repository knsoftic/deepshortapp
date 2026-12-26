@extends('layouts.app')

@section('title', $root->name)

@push('scripts')
    <script src="@asset('assets/js/studio.js')" defer></script>
    @if ($livePreview)<script src="@asset('assets/js/studio-live.js')" defer></script>@endif
@endpush

@php
    $config = [
        'generate' => route('studio.generate', $active->slug),
        'photo' => route('studio.photo'),
        'remember' => 'ds-studio-'.$root->id,
    ] + ($livePreview ? ['preview' => route('studio.preview', $active->slug)] : [])
      + ($showOptions ? ['options' => route('studio.options', $active->slug)] : []);
@endphp

@section('content')
    <a class="back-link" href="{{ route('templates', $root->category ? ['category' => $root->category->slug] : []) }}"><x-icon name="arrow-left" :size="18" /> {{ $root->category?->name ?? 'Templates' }}</a>

    <div class="studio">
        {{-- Picture area: a watermarked sample, then the finished image (always drawn on the server) --}}
        <section class="studio-preview">
            <div class="studio-stage">
                <img data-stage src="{{ route('templates.thumb', $active) }}?v={{ $active->version() }}" alt="{{ $active->name }}" draggable="false">
                @if ($livePreview)<span class="studio-busy" data-busy hidden><span class="spinner"></span></span>@endif
            </div>
            @unless ($livePreview)
                <p class="studio-sample-note" data-sample-note><x-icon name="image" :size="16" /> Sample picture. Your own image appears after you press Generate.</p>
            @endunless
            @if ($family->count() > 1)
                <nav class="variant-strip" aria-label="Styles">
                    @foreach ($family as $item)
                        <a class="variant {{ $item->is($active) ? 'is-active' : '' }}" href="{{ route('studio.show', $root->slug) }}{{ $item->is($root) ? '' : '?v='.$item->slug }}" title="{{ $item->is($root) ? 'Original' : $item->name }}">
                            <img src="{{ route('templates.thumb', $item) }}?v={{ $item->version() }}" alt="{{ $item->name }}" loading="lazy" draggable="false">
                        </a>
                    @endforeach
                </nav>
            @endif
        </section>

        <section class="studio-panel card">
            <header class="studio-head">
                <h2>{{ $active->is($root) ? $root->name : $root->name.' · '.$active->name }}</h2>
                @if ($root->description)<p class="muted">{{ $root->description }}</p>@endif
                <p class="studio-tags">
                    <span class="pill">{{ $active->width }} × {{ $active->height }} px</span>
                    @if ($root->status !== 'published')<span class="pill pill-warning">Draft — only admins see this</span>@endif
                </p>
            </header>

            <form class="form studio-form" data-studio-form novalidate>
                @forelse ($inputs as $field)
                    @php
                        $id = 'in-'.$field['key'];
                        $name = $field['type'] === 'image' ? "photos[{$field['key']}]" : "values[{$field['key']}]";
                    @endphp
                    <div class="field" data-field="{{ $name }}">
                        <label class="field-label" for="{{ $id }}">
                            {{ $field['label'] }} @if ($field['required'])<span class="req" title="Required">*</span>@endif
                        </label>

                        @if ($field['type'] === 'image')
                            <input type="hidden" name="{{ $name }}" data-photo-token>
                            <label class="photo-pick" for="{{ $id }}">
                                <span class="photo-pick-img" data-photo-thumb><x-icon name="image" :size="26" /></span>
                                <span>
                                    <strong data-photo-label>Choose a photo</strong>
                                    <small>JPG, PNG or WebP · up to 12 MB</small>
                                </span>
                            </label>
                            <input id="{{ $id }}" class="visually-hidden" type="file" accept="image/jpeg,image/png,image/webp" data-photo-input>
                        @elseif ($field['type'] === 'multiline')
                            <div class="field-control">
                                <textarea id="{{ $id }}" name="{{ $name }}" rows="3" maxlength="{{ $field['max'] }}" placeholder="{{ $field['placeholder'] }}" @required($field['required'])>{{ $field['default'] }}</textarea>
                            </div>
                        @elseif ($field['type'] === 'select' || $field['type'] === 'random_pick')
                            @php $start = \App\Rendering\TemplateFields::initial($field); @endphp
                            <div class="field-control {{ $field['type'] === 'random_pick' ? 'has-dice' : '' }}">
                                <select id="{{ $id }}" name="{{ $name }}" @required($field['required'])>
                                    @unless ($field['required'])<option value="">—</option>@endunless
                                    @foreach ($field['options'] ?? [] as $option)
                                        <option value="{{ $option }}" @selected($option === $start)>{{ $option }}</option>
                                    @endforeach
                                </select>
                                @if ($field['type'] === 'random_pick')
                                    <button class="field-dice" type="button" data-dice="pick" title="Pick another at random" aria-label="Pick another at random"><x-icon name="refresh" :size="18" /></button>
                                @endif
                            </div>
                        @else
                            @php
                                [$type, $mode, $auto] = match ($field['type']) {
                                    'number', 'random_number' => ['text', 'decimal', 'off'],
                                    'phone' => ['tel', 'tel', 'tel'],
                                    'random_phone' => ['tel', 'tel', 'off'],
                                    'email' => ['email', 'email', 'email'],
                                    'date' => ['date', null, 'off'],
                                    'time', 'random_time' => ['time', null, 'off'],
                                    'url' => ['text', 'url', 'url'],
                                    default => ['text', null, 'off'],
                                };
                                $dice = match ($field['type']) {
                                    'random_number' => ['data-dice' => 'number', 'data-from' => $field['from'], 'data-to' => $field['to'], 'data-step' => $field['step'] ?? 1, 'data-decimals' => $field['decimals']],
                                    'random_phone' => ['data-dice' => 'phone', 'data-codes' => implode(',', \App\Rendering\TemplateFields::phoneCodes($field))],
                                    'random_time' => ['data-dice' => 'time', 'data-from' => $field['time_from'], 'data-to' => $field['time_to']],
                                    'random_name' => ['data-dice' => 'name', 'data-names' => json_encode(\App\Rendering\RandomNames::many($field['names'], $field['style']))],
                                    default => null,
                                };
                            @endphp
                            <div class="field-control {{ $dice ? 'has-dice' : '' }}">
                                @if ($field['type'] === 'random_number' && $field['prefix'] !== '')<span class="field-affix">{{ $field['prefix'] }}</span>@endif
                                <input id="{{ $id }}" type="{{ $type }}" name="{{ $name }}" value="{{ \App\Rendering\TemplateFields::initial($field) }}" maxlength="{{ $field['max'] }}" placeholder="{{ $field['placeholder'] }}" autocomplete="{{ $auto }}" @if ($mode) inputmode="{{ $mode }}" @endif @required($field['required'])>
                                @if ($dice)
                                    <button class="field-dice" type="button" @foreach ($dice as $attr => $val) {{ $attr }}="{{ $val }}" @endforeach title="Roll a new random value" aria-label="Roll a new random value"><x-icon name="refresh" :size="18" /></button>
                                @endif
                            </div>
                            @if ($field['type'] === 'random_phone' && count($field['networks']) > 1)
                                <div class="time-range">
                                    <span>Network</span>
                                    <select name="ranges[{{ $field['key'] }}][network]" aria-label="{{ $field['label'] }}: network" data-range-network>
                                        <option value="" data-codes="{{ implode(',', \App\Rendering\TemplateFields::phoneCodes($field)) }}">Any network</option>
                                        @foreach (\App\Rendering\TemplateFields::phoneNetworks($field) as $netKey => $net)
                                            <option value="{{ $netKey }}" data-codes="{{ implode(',', $net[1]) }}">{{ $net[0] }} ({{ $net[2] }})</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif
                            @if ($field['type'] === 'random_phone')<p class="field-hint">A random number with a real network code — tap the arrows for a new one, or type your own.</p>@endif
                            @if ($field['type'] === 'random_time')
                                <div class="time-range" data-time-range>
                                    <span>Random between</span>
                                    <input type="time" name="ranges[{{ $field['key'] }}][from]" value="{{ $field['time_from'] }}" aria-label="{{ $field['label'] }}: random from" data-range-from>
                                    <span>and</span>
                                    <input type="time" name="ranges[{{ $field['key'] }}][to]" value="{{ $field['time_to'] }}" aria-label="{{ $field['label'] }}: random to" data-range-to>
                                </div>
                                <p class="field-hint">Set your own range — the arrows{{ $showOptions ? " and the 6 options" : "" }} pick a time inside it. You can also type an exact time above.</p>
                            @endif
                            @if ($field['type'] === 'random_number')
                                <div class="time-range num-range" data-num-range>
                                    <label><span>Minimum</span><input type="text" inputmode="decimal" maxlength="16" name="ranges[{{ $field['key'] }}][from]" value="{{ \App\Rendering\TemplateFields::plainNumber($field['from']) }}" data-range-from></label>
                                    <label><span>Maximum</span><input type="text" inputmode="decimal" maxlength="16" name="ranges[{{ $field['key'] }}][to]" value="{{ \App\Rendering\TemplateFields::plainNumber($field['to']) }}" data-range-to></label>
                                    <label><span>Step</span><input type="text" inputmode="decimal" maxlength="16" name="ranges[{{ $field['key'] }}][step]" value="{{ \App\Rendering\TemplateFields::plainNumber($field['step'] ?? 1) }}" data-range-step></label>
                                </div>
                                <p class="field-hint">Step 100 gives 1,000 · 1,100 · 1,200 … The arrows{{ $showOptions ? ' and the 6 options' : '' }} pick inside your range, or type your own amount.</p>
                            @endif
                        @endif
                        <p class="field-error" data-error hidden></p>
                    </div>
                @empty
                    <p class="muted-note"><x-icon name="check" :size="16" /> Nothing to fill in — this design is ready to download.</p>
                @endforelse

                <fieldset class="studio-output">
                    <legend class="field-label">Download as</legend>
                    <div class="seg" role="radiogroup" aria-label="File type">
                        <label><input type="radio" name="format" value="png" checked> <span>PNG</span></label>
                        <label><input type="radio" name="format" value="jpg"> <span>JPG</span></label>
                    </div>
                    <div class="seg" role="radiogroup" aria-label="Size">
                        @foreach ($scales as $scale)
                            <label title="{{ $active->width * $scale }} × {{ $active->height * $scale }} px">
                                <input type="radio" name="scale" value="{{ $scale }}" @checked($loop->first)>
                                <span>{{ $scale }}x <small>{{ $active->width * $scale }}×{{ $active->height * $scale }}</small></span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                @if (! $canUse)
                    <div class="unlock-card">
                        <span class="start-icon"><x-icon name="crown" :size="20" /></span>
                        <div class="grow stack-sm">
                            <strong>Premium {{ \App\Support\Settings::word(1, true) }}</strong>
                            <small>{{ $livePreview ? 'Try it in the preview. ' : '' }}To download it, get a plan that includes it.</small>
                            <div class="row wrap">
                                @forelse ($unlockPlans as $unlock)
                                    <a class="btn btn-primary btn-sm" href="{{ route('checkout', $unlock) }}">{{ $unlock->name }} · {{ $unlock->priceLabel() }}</a>
                                @empty
                                    <a class="btn btn-outline btn-sm" href="{{ route('plans') }}">See plans</a>
                                @endforelse
                            </div>
                        </div>
                    </div>
                @elseif (! $entitled)
                    <a class="plan-strip" href="{{ route('plans') }}">
                        <x-icon name="crown" :size="20" />
                        <span>{{ $site['studio.free_note'] }} 2x / 3x sizes are included in every plan.</span>
                    </a>
                @endif

                @if ($showOptions)
                    <div class="options-cta">
                        <button type="button" class="btn btn-outline btn-block" data-options><x-icon name="grid" :size="18" /> <span>Show 6 options</span></button>
                        <small class="muted">Some values look better than others. See 6 versions with different random values and tap the one you like.</small>
                    </div>
                @endif

                <p class="field-error" data-form-error hidden></p>
                @if ($canUse)
                    <button type="submit" class="btn btn-primary btn-block" data-generate>
                        <x-icon name="sparkle" :size="18" /> <span>{{ $site['studio.generate'] }}</span>
                    </button>
                @endif
            </form>

            <div class="studio-result" data-result hidden>
                <p class="studio-result-title"><x-icon name="check" :size="18" /> Your image is ready</p>
                <img data-result-img alt="Your finished image" draggable="false">
                <div class="row">
                    <a class="btn btn-primary" data-result-download href="#"><x-icon name="download" :size="18" /> Download</a>
                    <a class="btn btn-outline" href="{{ route('designs') }}">My Designs</a>
                </div>
            </div>
        </section>
    </div>

    @if ($showOptions)
        <dialog class="options-dialog" data-options-sheet aria-labelledby="options-title">
            <header class="options-head">
                <div>
                    <h3 id="options-title">Pick the ones you like</h3>
                    <small class="muted">Small watermarked previews. Tap to select. Use one in the form{{ $canUse ? ', or download the ones you picked (each is saved in My Designs)' : '' }}.</small>
                </div>
                <button type="button" class="icon-btn" data-options-close aria-label="Close"><x-icon name="x" :size="20" /></button>
            </header>
            <div class="options-grid" data-options-grid></div>
            <div class="options-done" data-options-done hidden></div>
            <footer class="options-foot">
                <span class="options-status" data-options-status aria-live="polite"></span>
                <div class="options-actions">
                    <button type="button" class="btn btn-ghost btn-sm" data-options-all>Select all</button>
                    <button type="button" class="btn btn-outline btn-sm" data-options-more><x-icon name="refresh" :size="16" /> 6 more</button>
                    <button type="button" class="btn btn-outline btn-sm" data-options-use disabled>Use in form</button>
                    @if ($canUse)
                        <button type="button" class="btn btn-primary btn-sm" data-options-download disabled><x-icon name="download" :size="16" /> <span>Download</span></button>
                    @endif
                </div>
            </footer>
        </dialog>
    @endif

    <script type="application/json" id="studio-config">@json($config)</script>
@endsection
