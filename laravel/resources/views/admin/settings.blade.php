@extends('layouts.app')

@section('title', 'Site settings')

@section('content')
    <div class="page-head">
        <div>
            <h2>Site settings</h2>
            <p>Every text users see, the colour theme and announcements. Changes go live as soon as you save.</p>
        </div>
    </div>

    <div class="settings-layout">
        <nav class="settings-nav" aria-label="Sections">
            @foreach ($groups as $group => $fields)
                <a href="#{{ Str::slug($group) }}">{{ $group }}</a>
            @endforeach
        </nav>

        <form class="stack" method="POST" action="{{ route('admin.settings.update') }}">
            @csrf @method('PUT')

            @foreach ($groups as $group => $fields)
                <section class="panel settings-group" id="{{ Str::slug($group) }}">
                    <div class="panel-head"><h3>{{ $group }}</h3></div>
                    <div class="panel-body">
                        @foreach ($fields as $key => [$label, $type, $default, $help])
                            @php $name = str_replace('.', '__', $key); $value = $values[$key]; @endphp

                            @if ($type === 'toggle')
                                <label class="switch">
                                    <input type="checkbox" name="{{ $name }}" value="1" @checked($value === '1')>
                                    <span class="switch-track"></span> {{ $label }}
                                </label>
                                @if ($help)<span class="setting-help">{{ $help }}</span>@endif
                            @elseif ($type === 'theme')
                                <div class="setting">
                                    <span class="setting-label">{{ $label }}</span>
                                    <div class="theme-picker">
                                        @foreach ($themes as $themeKey => $theme)
                                            <label class="theme-option">
                                                <input type="radio" name="{{ $name }}" value="{{ $themeKey }}" @checked($value === $themeKey)>
                                                <span class="theme-card"><span class="theme-swatch swatch-{{ $themeKey }}"></span>{{ $theme['label'] }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                    @if ($help)<span class="setting-help">{{ $help }}</span>@endif
                                </div>
                            @else
                                <label class="setting">
                                    <span class="setting-label">{{ $label }}</span>
                                    @if ($type === 'textarea')
                                        <textarea class="textarea" name="{{ $name }}" maxlength="2000" rows="3">{{ $value }}</textarea>
                                    @elseif (str_starts_with($type, 'select:'))
                                        <select class="select" name="{{ $name }}">
                                            @foreach (explode(',', substr($type, 7)) as $pair)
                                                @php [$optValue, $optLabel] = explode('=', $pair); @endphp
                                                <option value="{{ $optValue }}" @selected($value === $optValue)>{{ $optLabel }}</option>
                                            @endforeach
                                        </select>
                                    @elseif ($type === 'number')
                                        <input class="input" type="number" name="{{ $name }}" value="{{ $value }}" min="0" max="1000000" step="1" inputmode="numeric">
                                    @else
                                        <input class="input" name="{{ $name }}" value="{{ $value }}" maxlength="255" placeholder="{{ $default }}">
                                    @endif
                                    @if ($help)<span class="setting-help">{{ $help }}</span>@endif
                                </label>
                            @endif
                        @endforeach
                    </div>
                </section>
            @endforeach

            <div class="save-bar">
                <span class="muted">Saved changes appear for users immediately.</span>
                <button class="btn btn-primary btn-sm" type="submit"><x-icon name="save" :size="16" /> Save settings</button>
            </div>
        </form>
    </div>
@endsection
