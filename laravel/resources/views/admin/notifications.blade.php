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
        <form class="panel-body notice-compose" method="POST" action="{{ route('admin.notifications.send') }}" enctype="multipart/form-data" data-confirm="Send this notification now? It cannot be taken back." data-notice-form>
            @csrf
            <div class="stack">
                <p class="muted">
                    {{ number_format($phones['all']) }} {{ Str::plural('phone', $phones['all']) }} with notifications on
                    ({{ number_format($phones['paid']) }} paid, {{ number_format($phones['free']) }} free) out of {{ number_format($users) }} active users.
                    Everyone you send to also sees it in the app's notification list, even with notifications off.
                </p>

                <div class="setting">
                    <span class="setting-label">Look</span>
                    <div class="style-pick">
                        @foreach (\App\Models\UserNotice::STYLES as $value => [$label, $icon])
                            <label class="style-chip style-{{ $value }}">
                                <input type="radio" name="style" value="{{ $value }}" @checked(old('style', 'info') === $value) data-style-input>
                                <span><x-icon :name="$icon" :size="16" /> {{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>

                <div class="setting">
                    <label class="setting-label" for="n-title">Title</label>
                    <input class="input" id="n-title" name="title" maxlength="60" required value="{{ old('title') }}" placeholder="e.g. Eid offer: 30% off all plans" data-preview-input="title">
                    @error('title')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="setting">
                    <label class="setting-label" for="n-body">Short message <small class="muted">(shows on the phone)</small></label>
                    <textarea class="input" id="n-body" name="body" rows="2" maxlength="200" required placeholder="Short and clear, up to 200 letters." data-preview-input="body">{{ old('body') }}</textarea>
                    @error('body')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="setting">
                    <label class="setting-label" for="n-details">More details <small class="muted">(optional, shows inside the app)</small></label>
                    <textarea class="input" id="n-details" name="details" rows="4" maxlength="2000" placeholder="Full offer, steps, dates… Line breaks are kept." data-preview-input="details">{{ old('details') }}</textarea>
                    @error('details')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="setting">
                    <label class="setting-label" for="n-image">Picture <small class="muted">(optional · JPG, PNG or WEBP · wide pictures look best)</small></label>
                    <input class="input" type="file" id="n-image" name="image" accept="image/jpeg,image/png,image/webp" data-notice-image>
                    @error('image')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="form-grid">
                    <div class="setting">
                        <label class="setting-label" for="n-button">Button text <small class="muted">(optional)</small></label>
                        <input class="input" id="n-button" name="button" maxlength="24" value="{{ old('button') }}" placeholder="e.g. Get the offer" data-preview-input="button">
                        @error('button')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="setting">
                        <label class="setting-label" for="n-link">Opens</label>
                        <select class="select" id="n-link" name="link" data-link-select>
                            @foreach ($links as $value => $label)
                                <option value="{{ $value }}" @selected(old('link', 'plans') === $value)>{{ $label }}</option>
                            @endforeach
                            <option value="custom" @selected(old('link') === 'custom')>Another page of this site…</option>
                        </select>
                    </div>
                </div>
                <div class="setting" data-link-path @if (old('link') !== 'custom') hidden @endif>
                    <label class="setting-label" for="n-path">Page address</label>
                    <input class="input" id="n-path" name="path" maxlength="200" value="{{ old('path') }}" placeholder="/t/eid-card">
                    @error('path')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="form-grid">
                    <div class="setting">
                        <label class="setting-label" for="n-audience">Send to</label>
                        <select class="select" id="n-audience" name="audience" data-audience-select>
                            @foreach (\App\Models\UserNotice::AUDIENCES as $value => $label)
                                <option value="{{ $value }}" @selected(old('audience', 'all') === $value)>{{ $label }} ({{ number_format($phones[$value]) }} {{ Str::plural('phone', $phones[$value]) }})</option>
                            @endforeach
                            @if ($plans->isNotEmpty())<option value="plan" @selected(old('audience') === 'plan')>Users of one plan…</option>@endif
                            <option value="person" @selected(old('audience') === 'person')>One person…</option>
                            <option value="me" @selected(old('audience') === 'me')>Only me (test first)</option>
                        </select>
                    </div>
                    <div class="setting" data-when-audience="plan" @if (old('audience') !== 'plan') hidden @endif>
                        <label class="setting-label" for="n-plan">Plan</label>
                        <select class="select" id="n-plan" name="plan_id">
                            @foreach ($plans as $plan)
                                <option value="{{ $plan->id }}" @selected((int) old('plan_id') === $plan->id)>{{ $plan->name }}</option>
                            @endforeach
                        </select>
                        @error('plan_id')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="setting" data-when-audience="person" @if (old('audience') !== 'person') hidden @endif>
                        <label class="setting-label" for="n-whatsapp">Their WhatsApp number</label>
                        <input class="input" id="n-whatsapp" name="whatsapp" maxlength="25" inputmode="tel" value="{{ old('whatsapp') }}" placeholder="0300 1234567">
                        @error('whatsapp')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                </div>

                <div class="form-grid">
                    <label class="switch">
                        <input type="checkbox" name="popup" value="1" @checked(old('popup'))>
                        <span class="switch-track"></span> Also show as a popup when they open the app
                    </label>
                    <div class="setting">
                        <label class="setting-label" for="n-expires">Remove from the app after</label>
                        <select class="select" id="n-expires" name="expires_in">
                            @foreach ([0 => 'Never', 1 => '1 day', 2 => '2 days', 3 => '3 days', 7 => '1 week', 14 => '2 weeks', 30 => '1 month'] as $days => $label)
                                <option value="{{ $days }}" @selected((int) old('expires_in') === $days)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div><button class="btn btn-primary" type="submit"><x-icon name="send" :size="16" /> Send notification</button></div>
            </div>

            <aside class="notice-preview" aria-label="Preview">
                <small class="muted">On the phone</small>
                <div class="np-phone">
                    <div class="np-top"><img src="{{ asset('icons/icon-192.png') }}" alt="" width="18" height="18"> <span>{{ $site['brand.name'] ?? 'Deep Shot' }}</span> <span class="muted">· now</span></div>
                    <strong data-preview="title">Your title</strong>
                    <p data-preview="body">Your short message</p>
                    <img class="np-image" alt="" hidden data-preview-image>
                    <span class="np-action" data-preview="button" hidden></span>
                </div>
                <small class="muted">In the app</small>
                <div class="np-card style-info" data-preview-card>
                    <span class="notice-icon"><x-icon name="sparkle" :size="18" /></span>
                    <div class="grow">
                        <span class="np-chip" data-preview-style>Update</span>
                        <strong data-preview="title">Your title</strong>
                        <p data-preview="details" class="np-details">Your short message</p>
                        <img class="np-image" alt="" hidden data-preview-image>
                        <span class="btn btn-primary btn-xs" data-preview="button" hidden></span>
                    </div>
                </div>
            </aside>
        </form>
    </section>

    @if ($sent->isNotEmpty())
        <section class="panel">
            <div class="panel-head"><h3><x-icon name="clock" :size="18" /> Sent by admins</h3></div>
            <ul class="list">
                @foreach ($sent as $notice)
                    <li>
                        @if ($notice->image)<img class="sent-thumb" src="{{ $notice->imageUrl() }}" alt="" width="56" height="42" loading="lazy">@else<span class="notice-icon style-{{ $notice->style }}"><x-icon :name="$notice->icon()" :size="18" /></span>@endif
                        <span class="grow">
                            <strong>{{ $notice->title }}</strong>
                            <small>{{ Str::limit($notice->body, 110) }}</small>
                            <small class="muted">{{ $notice->styleLabel() }} · {{ $notice->user_id ? 'To '.($notice->user?->name ?? 'a removed user') : $notice->audienceLabel() }} · {{ $notice->sender?->name ?? 'Admin' }}
                                @if ($notice->popup) · popup @endif
                                @if ($notice->expires_at) · {{ $notice->expires_at->isPast() ? 'ended' : 'until '.$notice->expires_at->format('d M') }} @endif ·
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

            <div class="sound-row">
                <label class="switch">
                    <input type="checkbox" data-sound-toggle>
                    <span class="switch-track"></span> Tune and pop-up for new chats and alerts while the admin panel is open (this device)
                </label>
                <button class="btn btn-ghost btn-sm" type="button" data-sound-test><x-icon name="play" :size="16" /> Play tune</button>
            </div>

            @include('partials.phone-alert-help')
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
