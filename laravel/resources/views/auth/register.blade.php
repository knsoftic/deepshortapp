@extends('layouts.auth')

@section('title', 'Create account')

@section('content')
    <h1 class="auth-title">{{ ($site['auth.register_title'] ?? '') ?: 'Create your account' }}</h1>
    @if (filled($site['auth.register_subtitle'] ?? ''))
        <p class="auth-sub">{{ $site['auth.register_subtitle'] }}</p>
    @endif

    @include('partials.flash')

    <form method="POST" action="{{ route('register.store') }}" class="form">
        @csrf
        @include('partials.bot-guard')

        <div class="field">
            <label class="field-label" for="name">Full name</label>
            <div class="field-control @error('name') has-error @enderror">
                <x-icon name="user" :size="20" />
                <input id="name" type="text" name="name" value="{{ old('name') }}" autocomplete="name" maxlength="60" required autofocus>
            </div>
            @error('name')<p class="field-error">{{ $message }}</p>@enderror
        </div>

        <div class="field">
            <label class="field-label" for="whatsapp">WhatsApp number</label>
            <div class="field-control @error('whatsapp') has-error @enderror">
                <x-icon name="phone" :size="20" />
                <input id="whatsapp" type="tel" name="whatsapp" value="{{ old('whatsapp') }}" autocomplete="tel" inputmode="tel" maxlength="25" placeholder="03xx xxxxxxx" required>
            </div>
            @error('whatsapp')<p class="field-error">{{ $message }}</p>@enderror
            <p class="field-hint">You will log in with this number. We do not send any code.</p>
        </div>

        <div class="field">
            <label class="field-label" for="password">Password</label>
            <div class="field-control @error('password') has-error @enderror">
                <x-icon name="lock" :size="20" />
                <input id="password" type="password" name="password" autocomplete="new-password" minlength="8" maxlength="128" required data-strength>
                <button type="button" class="field-btn" data-toggle-password aria-label="Show password">
                    <x-icon name="eye" :size="20" />
                </button>
            </div>
            <div class="strength" data-strength-meter hidden>
                <span class="strength-bar"><span></span></span>
                <span class="strength-text"></span>
            </div>
            @error('password')<p class="field-error">{{ $message }}</p>@enderror
            <p class="field-hint">At least 8 characters with upper &amp; lower case letters and a number.</p>
        </div>

        <div class="field">
            <label class="field-label" for="password_confirmation">Confirm password</label>
            <div class="field-control">
                <x-icon name="lock" :size="20" />
                <input id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" maxlength="128" required>
            </div>
        </div>

        <button type="submit" class="btn btn-primary btn-block">Create account</button>
    </form>

    <p class="auth-switch">Already have an account? <a href="{{ route('login') }}">Log in</a></p>

    <p class="auth-note"><x-icon name="phone" :size="16" /> This device becomes your account's only device.</p>
@endsection
