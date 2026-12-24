@extends('layouts.app')

@section('title', 'AI settings')

@section('content')
    <div class="page-head">
        <div>
            <h2>AI settings</h2>
            <p>Pick the AI that reads the words when you turn a design image into a template. Each service keeps its own key. Keys are stored encrypted and never shown again; the design image is sent to the service you pick.</p>
        </div>
        <span class="pill {{ $ready ? 'pill-success' : '' }}">{{ $ready ? 'Ready' : 'Not set up' }}</span>
    </div>

    @if ($errors->any())<p class="alert alert-danger">{{ $errors->first() }}</p>@endif

    <form class="stack" method="POST" action="{{ route('admin.ai-settings.update') }}" autocomplete="off">
        @csrf @method('PUT')

        @foreach ($providers as $key => $p)
            <details class="panel ai-provider" @if ($key === $active) open @endif>
                <summary class="panel-head">
                    <label class="ai-pick">
                        <input type="radio" name="provider" value="{{ $key }}" @checked($key === $active)>
                        <span><strong>{{ $p['label'] }}</strong> <small class="muted">{{ $p['note'] }}</small></span>
                    </label>
                    @if ($p['has_key'])<span class="pill pill-success">Key saved</span>@endif
                </summary>
                <div class="panel-body form-grid">
                    <label class="setting">
                        <span class="setting-label">Model</span>
                        <input class="input mono" name="models[{{ $key }}]" value="{{ old("models.$key", $p['model_value']) }}" maxlength="120" placeholder="{{ $p['model'] ?: 'model name' }}">
                        <span class="setting-help">Must be able to read images. Leave empty for {{ $p['model'] ?: 'the service default' }}.</span>
                    </label>
                    <label class="setting">
                        <span class="setting-label">API key</span>
                        <input class="input" type="password" name="keys[{{ $key }}]" maxlength="400" autocomplete="new-password" placeholder="{{ $p['has_key'] ? 'Saved. Leave empty to keep it' : 'Paste the API key' }}">
                        @if ($p['keys'])<span class="setting-help">Get one at <a href="{{ $p['keys'] }}" target="_blank" rel="noopener noreferrer">{{ parse_url($p['keys'], PHP_URL_HOST) }}</a></span>@endif
                        @if ($p['has_key'])
                            <label class="check-line"><input type="checkbox" name="remove_keys[{{ $key }}]" value="1"> Remove the saved key</label>
                        @endif
                    </label>
                    @if ($key === 'custom')
                        <label class="setting span-2">
                            <span class="setting-label">API address</span>
                            <input class="input mono" name="base_url" value="{{ old('base_url', $baseUrl) }}" maxlength="200" placeholder="https://api.example.com/v1">
                            <span class="setting-help">The part before /chat/completions. Public https addresses only.</span>
                        </label>
                    @endif
                    @if ($key === 'anthropic' && ! $sdk)
                        <p class="alert alert-danger span-2">The Claude library is missing on this server.</p>
                    @endif
                </div>
            </details>
        @endforeach

        <div class="row"><button class="btn btn-primary" type="submit">Save</button></div>
    </form>

    <form method="POST" action="{{ route('admin.ai-settings.test') }}" class="panel panel-body">
        @csrf
        <p class="muted">Save first, then check that the chosen AI answers. It reads a small test picture.</p>
        <button class="btn btn-soft btn-sm" type="submit" data-busy-label="Asking the AI…"><x-icon name="wand" :size="16" /> Test the chosen AI</button>
    </form>
@endsection
