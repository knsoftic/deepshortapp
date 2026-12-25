@extends('layouts.app')

@section('title', 'Account')

@section('content')
    <section class="card profile">
        <span class="avatar avatar-lg">{{ $user->initials() }}</span>
        <div>
            <h2>{{ $user->name }}</h2>
            <p>{{ \App\Support\Phone::display($user->whatsapp) }}</p>
            <small>Member since {{ $user->created_at->format('M Y') }}</small>
        </div>
    </section>

    <div class="account-grid">
        <section class="card">
            <h3 class="card-title"><x-icon name="phone" :size="20" /> {{ $devices->count() > 1 ? 'Your devices' : 'Locked device' }}</h3>
            @forelse ($devices as $device)
                <p class="big-line">{{ $device['label'] }} <span class="device-id">{{ $device['id'] }}</span>@if ($device['current']) <span class="pill pill-success">This device</span>@endif</p>
                @if ($device['since'])<p class="muted">Linked on {{ $device['since']->format('d M Y, h:i A') }}</p>@endif
            @empty
                <p class="big-line">Not linked yet</p>
            @endforelse
            <p class="muted">Your account opens only on {{ $devices->count() > 1 ? 'these devices' : 'this device' }}.@if ($maxDevices > 1 && $devices->count() < $maxDevices) Need it on another phone too? Log in there and tap “Use it on both devices”; our team approves it.@endif</p>
        </section>

        <section class="card">
            <h3 class="card-title"><x-icon name="crown" :size="20" /> Subscription</h3>
            @if ($subscription)
                <p class="big-line">{{ $subscription->planLabel() }} <span class="pill pill-success">Active</span></p>
                <p class="muted">Until {{ $subscription->ends_at->format($subscription->daysLeft() <= 2 ? 'd M Y, h:i A' : 'd M Y') }} · {{ $subscription->timeLeft() }}</p>
            @else
                <p class="big-line">No active plan</p>
                <a class="btn btn-outline" href="{{ route('plans') }}">View plans</a>
            @endif
        </section>

        @if ($themes)
            <section class="card">
                <h3 class="card-title"><x-icon name="sparkle" :size="20" /> Theme</h3>
                <form method="POST" action="{{ route('account.theme') }}" class="form">
                    @csrf
                    @method('PUT')
                    <div class="theme-picks">
                        @foreach ($themes as $key => $theme)
                            <label class="theme-option">
                                <input type="radio" name="theme" value="{{ $key }}" @checked($myTheme === $key)>
                                <span class="theme-card"><span class="theme-swatch swatch-{{ $key }}"></span>{{ $theme['label'] }}</span>
                            </label>
                        @endforeach
                    </div>
                    <button type="submit" class="btn btn-primary">Use this theme</button>
                </form>
            </section>
        @endif

        <section class="card">
            <h3 class="card-title"><x-icon name="user" :size="20" /> Profile</h3>
            <form method="POST" action="{{ route('account.profile') }}" class="form">
                @csrf
                @method('PUT')
                <div class="field">
                    <label class="field-label" for="name">Full name</label>
                    <div class="field-control @error('name', 'profile') has-error @enderror">
                        <input id="name" type="text" name="name" value="{{ old('name', $user->name) }}" autocomplete="name" maxlength="60" required>
                    </div>
                    @error('name', 'profile')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <button type="submit" class="btn btn-primary">Save</button>
            </form>
        </section>

        <section class="card">
            <h3 class="card-title"><x-icon name="lock" :size="20" /> Change password</h3>
            <form method="POST" action="{{ route('account.password') }}" class="form">
                @csrf
                @method('PUT')
                <div class="field">
                    <label class="field-label" for="current_password">Current password</label>
                    <div class="field-control @error('current_password', 'password') has-error @enderror">
                        <input id="current_password" type="password" name="current_password" autocomplete="current-password" maxlength="128" required>
                    </div>
                    @error('current_password', 'password')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="field">
                    <label class="field-label" for="new_password">New password</label>
                    <div class="field-control @error('password', 'password') has-error @enderror">
                        <input id="new_password" type="password" name="password" autocomplete="new-password" minlength="8" maxlength="128" required>
                    </div>
                    @error('password', 'password')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="field">
                    <label class="field-label" for="password_confirmation">Confirm new password</label>
                    <div class="field-control">
                        <input id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" maxlength="128" required>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">Update password</button>
            </form>
        </section>
    </div>

    <section class="card">
        <h3 class="card-title"><x-icon name="clock" :size="20" /> Recent activity</h3>
        <ul class="activity">
            @forelse ($activities as $activity)
                <li class="{{ $activity->isWarning() ? 'is-warning' : '' }}">
                    <span class="activity-dot" aria-hidden="true"></span>
                    <span class="activity-text">
                        <strong>{{ $activity->label() }}</strong>
                        <small>{{ $activity->device_label }} · {{ $activity->ip_address }}</small>
                    </span>
                    <time datetime="{{ $activity->created_at->toIso8601String() }}">{{ $activity->created_at->diffForHumans() }}</time>
                </li>
            @empty
                <li class="muted">No activity yet.</li>
            @endforelse
        </ul>
    </section>

    <form method="POST" action="{{ route('logout') }}" class="logout-row">
        @csrf
        <button type="submit" class="btn btn-danger-soft btn-block"><x-icon name="logout" :size="18" /> Log out</button>
    </form>
@endsection
