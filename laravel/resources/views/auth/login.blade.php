@extends('layouts.auth')

@section('title', 'Log in')

@section('content')
    <h1 class="auth-title">{{ ($site['auth.login_title'] ?? '') ?: 'Welcome back' }}</h1>
    @if (filled($site['auth.login_subtitle'] ?? ''))
        <p class="auth-sub">{{ $site['auth.login_subtitle'] }}</p>
    @endif

    @include('partials.flash')

    <form method="POST" action="{{ route('login.store') }}" class="form">
        @csrf
        @include('partials.bot-guard')

        <div class="field">
            <label class="field-label" for="whatsapp">WhatsApp number</label>
            <div class="field-control @error('whatsapp') has-error @enderror">
                <x-icon name="phone" :size="20" />
                <input id="whatsapp" type="tel" name="whatsapp" value="{{ old('whatsapp') }}" autocomplete="username" inputmode="tel" maxlength="25" placeholder="03xx xxxxxxx" required autofocus>
            </div>
            @error('whatsapp')<p class="field-error">{{ $message }}</p>@enderror
        </div>

        <div class="field">
            <label class="field-label" for="password">Password</label>
            <div class="field-control">
                <x-icon name="lock" :size="20" />
                <input id="password" type="password" name="password" autocomplete="current-password" maxlength="128" required>
                <button type="button" class="field-btn" data-toggle-password aria-label="Show password">
                    <x-icon name="eye" :size="20" />
                </button>
            </div>
        </div>

        <button type="submit" class="btn btn-primary btn-block">Log in</button>
    </form>

    <p class="auth-switch">New to Deep Shot? <a href="{{ route('register') }}">Create an account</a></p>

    <p class="auth-note"><x-icon name="shield" :size="16" /> Your account works only on the device you sign up on.</p>
@endsection
