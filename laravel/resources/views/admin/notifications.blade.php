@extends('layouts.app')

@section('title', 'Notifications')

@push('scripts')<script src="@asset('assets/js/push.js')" defer></script>@endpush

@section('content')
    <div class="page-head">
        <div>
            <h2>Phone notifications</h2>
            <p>Get an alert on your phone for new chat messages, payments to approve, device requests and sign-ups, even when the app is closed.</p>
        </div>
    </div>

    <section class="panel">
        <div class="panel-body stack">
            @if ($publicKey)
                <div class="push-box" data-push data-key="{{ $publicKey }}" data-subscribe="{{ route('admin.notifications.subscribe') }}">
                    <span class="start-icon"><x-icon name="bell" :size="22" /></span>
                    <div class="grow stack-sm">
                        <strong data-push-state>Checking this phone…</strong>
                        <small class="muted" data-push-help>On iPhone, first add Deep Shot to the Home Screen (Share → Add to Home Screen), open it from there, then turn notifications on. Needs iOS 16.4 or newer.</small>
                    </div>
                    <button class="btn btn-primary btn-sm" type="button" data-push-on hidden>Turn on</button>
                </div>
            @else
                <p class="alert alert-danger">This server cannot create notification keys. Ask your host to enable OpenSSL.</p>
            @endif

            <form method="POST" action="{{ route('admin.notifications.test') }}">
                @csrf
                <button class="btn btn-soft btn-sm" type="submit" @disabled($devices->isEmpty())><x-icon name="bell" :size="16" /> Send a test notification</button>
            </form>
        </div>
    </section>

    @if ($devices->isNotEmpty())
        <section class="panel">
            <div class="panel-head"><h3><x-icon name="phone" :size="18" /> Your phones with notifications on</h3></div>
            <ul class="list">
                @foreach ($devices as $device)
                    <li>
                        <span class="grow"><strong>{{ Str::limit($device->device ?: 'Browser', 70) }}</strong><small>Added {{ $device->created_at->diffForHumans() }}{{ $device->last_used_at ? ' · last alert '.$device->last_used_at->diffForHumans() : '' }}</small></span>
                        <form method="POST" action="{{ route('admin.notifications.unsubscribe', $device) }}">
                            @csrf @method('DELETE')
                            <button class="btn btn-ghost btn-xs danger-text" type="submit">Turn off</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head"><h3><x-icon name="clock" :size="18" /> Recent alerts</h3></div>
        @if ($alerts->isEmpty())
            <div class="panel-body"><p class="muted">Nothing yet.</p></div>
        @else
            <ul class="list">
                @foreach ($alerts as $alert)
                    <li>
                        <a class="grow" href="{{ $alert->url }}"><strong>{{ $alert->title }}</strong><small>{{ $alert->body }}</small></a>
                        <small class="muted">{{ $alert->created_at?->diffForHumans(short: true) }}</small>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endsection
