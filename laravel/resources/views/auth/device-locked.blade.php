@extends('layouts.auth')

@section('title', 'Device locked')

@section('content')
    <div class="lock-badge"><x-icon name="shield" :size="30" /></div>
    <h1 class="auth-title">Account locked to another device</h1>
    <p class="auth-sub">For security, your account works only on devices our team has approved.</p>

    @include('partials.flash')

    <dl class="device-list">
        <div>
            <dt>Locked to</dt>
            <dd>{{ $boundLabel ?? 'Another device' }} <span class="device-id">{{ $boundId }}</span>@if ($boundAt) <small>since {{ $boundAt->format('d M Y') }}</small>@endif</dd>
            @foreach ($extras as $extra)
                <dd>{{ $extra->device_label ?? 'Another device' }} <span class="device-id">{{ \App\Security\DeviceGuard::shortId($extra->device_hash) }}</span></dd>
            @endforeach
        </div>
        <div>
            <dt>This device</dt>
            <dd>{{ $currentLabel }} <span class="device-id">{{ $currentId }}</span></dd>
        </div>
    </dl>

    @if ($requested)
        <div class="alert alert-info" role="status">
            <x-icon name="clock" :size="18" />
            <span>{{ $requested === 'add' ? 'Your request to use this device as well is pending.' : 'Your request to move to this device is pending.' }} Once approved, log in again on this device.</span>
        </div>
    @else
        <form method="POST" action="{{ route('device.request') }}" class="form device-choice">
            @csrf
            <input type="hidden" name="fp" data-fp>
            <button type="submit" name="type" value="move" class="btn btn-primary btn-block">Move my account to this device</button>
            @if ($canAdd)
                <button type="submit" name="type" value="add" class="btn btn-outline btn-block">Use it on both devices</button>
                <small class="muted">Up to {{ $maxDevices }} devices, only after our team approves.</small>
            @endif
        </form>
    @endif

    <p class="auth-switch"><a href="{{ route('login') }}">Back to log in</a></p>
@endsection
