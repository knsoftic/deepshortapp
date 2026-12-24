@extends('layouts.base')

@section('body-class', 'auth-body')

@section('body')
    <main class="auth">
        <div class="auth-card">
            <div class="brand brand-center">
                <img class="brand-logo" src="{{ asset('icons/icon-192.png') }}" alt="" width="44" height="44">
                <span class="brand-name">Deep Shot</span>
            </div>

            @yield('content')
        </div>

        <button type="button" class="install-chip" data-install hidden>
            <x-icon name="download" :size="18" /> Install app
        </button>
    </main>

    @include('partials.ios-install')
@endsection
