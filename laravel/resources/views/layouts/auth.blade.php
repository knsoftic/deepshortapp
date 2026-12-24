@extends('layouts.base')

@section('body-class', 'auth-body')

@section('body')
    <main class="auth">
        <div class="auth-card">
            <div class="brand brand-stack">
                <img class="brand-logo" src="{{ asset('brand/mark.png') }}" alt="" width="64" height="64">
                <x-wordmark :name="$site['brand.name'] ?? 'Deep Shot'" />
                @if (filled($site['brand.tagline'] ?? ''))
                    <p class="auth-tagline">{{ $site['brand.tagline'] }}</p>
                @endif
            </div>

            @yield('content')
        </div>

        <button type="button" class="install-chip" data-install hidden>
            <x-icon name="download" :size="18" /> Install app
        </button>
    </main>

    @include('partials.install-sheet')
@endsection
