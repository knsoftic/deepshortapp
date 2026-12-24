@extends('layouts.auth')

@section('title', 'Device locked')

@section('content')
    <div class="lock-badge"><x-icon name="shield" :size="30" /></div>
    <h1 class="auth-title">Account locked to another device</h1>
    <p class="auth-sub">For security, your Deep Shot account works on one device only.</p>

    @include('partials.flash')

    <dl class="device-list">
        <div>
            <dt>Locked to</dt>
            <dd>{{ $boundLabel ?? 'Another device' }} <span class="device-id">{{ $boundId }}</span>@if ($boundAt) <small>since {{ $boundAt->format('d M Y') }}</small>@endif</dd>
        </div>
        <div>
            <dt>This device</dt>
            <dd>{{ $currentLabel }} <span class="device-id">{{ $currentId }}</span></dd>
        </div>
    </dl>

    @if ($requested)
        <div class="alert alert-info" role="status">
            <x-icon name="clock" :size="18" />
            <span>Your device change request is pending. Once approved, log in again on this device.</span>
        </div>
    @else
        <form method="POST" action="{{ route('device.request') }}" class="form">
            @csrf
            <input type="hidden" name="fp" data-fp>
            <button type="submit" class="btn btn-primary btn-block">Request device change</button>
        </form>
    @endif

    <p class="auth-switch"><a href="{{ route('login') }}">Back to log in</a></p>
@endsection
