@extends('layouts.app')

@section('title', 'Notifications')

@section('content')
    <div class="page-head">
        <div>
            <h2>Notifications</h2>
            <p>Send offers and news to your users' phones, and get alerts yourself for chats, payments, device requests and sign-ups.</p>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head"><h3><x-icon name="send" :size="18" /> Send to users</h3></div>
        <form class="panel-body stack" method="POST" action="{{ route('admin.notifications.send') }}" data-confirm="Send this notification now? It cannot be taken back.">
            @csrf
            <p class="muted">
                {{ number_format($phones['all']) }} {{ Str::plural('phone', $phones['all']) }} with notifications on
                ({{ number_format($phones['paid']) }} paid, {{ number_format($phones['free']) }} free) out of {{ number_format($users) }} active users.
                Everyone in the group also sees it in the app's notification list, even with notifications off.
            </p>

            <div class="setting">
                <label class="setting-label" for="n-title">Title</label>
                <input class="input" id="n-title" name="title" maxlength="60" required value="{{ old('title') }}" placeholder="e.g. Eid offer: 30% off all plans">
                @error('title')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            <div class="setting">
                <label class="setting-label" for="n-body">Message</label>
                <textarea class="input" id="n-body" name="body" rows="3" maxlength="200" required placeholder="Short and clear, up to 200 letters.">{{ old('body') }}</textarea>
                @error('body')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            <div class="form-grid">
                <div class="setting">
                    <label class="setting-label" for="n-link">Opens</label>
                    <select class="select" id="n-link" name="link" data-link-select>
                        @foreach ($links as $value => $label)
                            <option value="{{ $value }}" @selected(old('link', 'plans') === $value)>{{ $label }}</option>
                        @endforeach
                        <option value="custom" @selected(old('link') === 'custom')>Another page of this site…</option>
                    </select>
                </div>
                <div class="setting">
                    <label class="setting-label" for="n-audience">Send to</label>
                    <select class="select" id="n-audience" name="audience">
                        @foreach (\App\Models\UserNotice::AUDIENCES as $value => $label)
                            <option value="{{ $value }}" @selected(old('audience', 'all') === $value)>{{ $label }} ({{ number_format($phones[$value]) }} {{ Str::plural('phone', $phones[$value]) }})</option>
                        @endforeach
                        <option value="me" @selected(old('audience') === 'me')>Only me (test first)</option>
                    </select>
                </div>
            </div>
            <div class="setting" data-link-path @if (old('link') !== 'custom') hidden @endif>
                <label class="setting-label" for="n-path">Page address</label>
                <input class="input" id="n-path" name="path" maxlength="200" value="{{ old('path') }}" placeholder="/t/eid-card">
                @error('path')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            <div><button class="btn btn-primary" type="submit"><x-icon name="send" :size="16" /> Send notification</button></div>
        </form>
    </section>

    @if ($sent->isNotEmpty())
        <section class="panel">
            <div class="panel-head"><h3><x-icon name="clock" :size="18" /> Sent to users</h3></div>
            <ul class="list">
                @foreach ($sent as $notice)
                    <li>
                        <span class="grow">
                            <strong>{{ $notice->title }}</strong>
                            <small>{{ Str::limit($notice->body, 110) }}</small>
                            <small class="muted">{{ \App\Models\UserNotice::AUDIENCES[$notice->audience] ?? $notice->audience }} · {{ $notice->sender?->name ?? 'Admin' }} ·
                                @if ($notice->done_at) delivered to {{ number_format($notice->woken) }} of {{ number_format($notice->phones) }} {{ Str::plural('phone', $notice->phones) }} @else sending… @endif</small>
                        </span>
                        <small class="muted">{{ $notice->created_at?->diffForHumans(short: true) }}</small>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head"><h3><x-icon name="bell" :size="18" /> Alerts on my phone</h3></div>
        <div class="panel-body stack">
            @if ($publicKey)
                <div class="push-box" data-push>
                    <span class="start-icon"><x-icon name="bell" :size="22" /></span>
                    <div class="grow stack-sm">
                        <strong data-push-state>Checking this phone…</strong>
                        <small class="muted">On iPhone, first add Deep Shot to the Home Screen (Share → Add to Home Screen), open it from there, then turn notifications on. Needs iOS 16.4 or newer.</small>
                    </div>
                    <button class="btn btn-primary btn-sm" type="button" data-push-on hidden>Turn on</button>
                </div>
            @else
                <p class="alert alert-danger">This server cannot create notification keys. Ask your host to enable OpenSSL.</p>
            @endif

            <form method="POST" action="{{ route('admin.notifications.test') }}">
                @csrf
                <button class="btn btn-soft btn-sm" type="submit" @disabled($devices->isEmpty())><x-icon name="bell" :size="16" /> Send a test alert</button>
            </form>
        </div>
    </section>

    @if ($devices->isNotEmpty())
        <section class="panel">
            <div class="panel-head"><h3><x-icon name="phone" :size="18" /> My phones with notifications on</h3></div>
            <ul class="list">
                @foreach ($devices as $device)
                    <li>
                        <span class="grow"><strong>{{ Str::limit($device->device ?: 'Browser', 70) }}</strong><small>Added {{ $device->created_at->diffForHumans() }}{{ $device->last_used_at ? ' · last notification '.$device->last_used_at->diffForHumans() : '' }}</small></span>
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
        <div class="panel-head"><h3><x-icon name="clock" :size="18" /> Recent admin alerts</h3></div>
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
