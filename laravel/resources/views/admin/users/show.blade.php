@extends('layouts.app')

@section('title', $user->name)

@section('content')
    <a class="muted-note" href="{{ route('admin.users.index') }}"><x-icon name="arrow-left" :size="16" /> All users</a>

    <section class="profile-head">
        <span class="avatar avatar-lg">{{ $user->initials() }}</span>
        <div class="grow">
            <h2>{{ $user->name }}</h2>
            <p>{{ \App\Support\Phone::display($user->whatsapp) }}</p>
            <div class="row">
                @if ($user->isAdmin())<span class="pill pill-primary">Admin</span>@endif
                <span class="pill {{ $user->status === 'active' ? 'pill-success' : 'pill-danger' }}">{{ ucfirst($user->status) }}</span>
                <span class="pill">{{ $designCount }} {{ Str::plural('design', $designCount) }}</span>
                <span class="pill">Joined {{ $user->created_at->format('d M Y') }}</span>
            </div>
        </div>
    </section>

    <div class="user-grid">
        <div class="stack">
            <section class="panel">
                <div class="panel-head"><h3><x-icon name="crown" :size="18" /> Subscription</h3></div>
                <div class="panel-body">
                    @if ($subscription)
                        <div class="plan-strip is-active">
                            <x-icon name="check" :size="20" />
                            <span><strong>{{ $subscription->planLabel() }}</strong> until {{ $subscription->ends_at->format('d M Y, h:i A') }} · {{ $subscription->timeLeft() }}</span>
                        </div>
                    @else
                        <div class="plan-strip"><x-icon name="alert" :size="20" /> <span>Free plan only.</span></div>
                    @endif

                    <form class="stack" method="POST" action="{{ route('admin.users.grant', $user) }}">
                        @csrf
                        <input class="input" name="note" maxlength="255" placeholder="Payment reference (optional)" aria-label="Payment reference">
                        <div class="row">
                            @foreach ($plans as $plan)
                                <button class="btn btn-primary btn-sm" type="submit" name="plan" value="{{ $plan->id }}">
                                    <x-icon name="plus" :size="16" /> Give {{ $plan->name }} ({{ $plan->lengthLabel() }})
                                </button>
                            @endforeach
                        </div>
                    </form>
                    <form class="timed-access" method="POST" action="{{ route('admin.users.grant-timed', $user) }}" data-timed-form>
                        @csrf
                        <strong class="timed-title"><x-icon name="clock" :size="16" /> Limited-time access</strong>
                        <div class="form-grid">
                            <label class="setting">
                                <span class="setting-label">Plan</span>
                                <select class="select" name="plan" required>
                                    @foreach ($plans as $plan)
                                        <option value="{{ $plan->id }}" @selected((int) old('plan') === $plan->id)>{{ $plan->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="setting">
                                <span class="setting-label">For</span>
                                <select class="select" name="length" data-timed-length>
                                    @foreach (['60' => '1 hour', '180' => '3 hours', '360' => '6 hours', '720' => '12 hours', '1440' => '1 day', '4320' => '3 days', '10080' => '1 week', '20160' => '2 weeks', '43200' => '30 days', 'custom' => 'Other…'] as $value => $label)
                                        <option value="{{ $value }}" @selected(old('length', '1440') === (string) $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                        </div>
                        <div class="form-grid" data-timed-custom @if (old('length') !== 'custom') hidden @endif>
                            <label class="setting"><span class="setting-label">How many</span><input class="input" type="number" name="amount" min="1" max="525600" value="{{ old('amount', 2) }}" inputmode="numeric"></label>
                            <label class="setting"><span class="setting-label">Of</span>
                                <select class="select" name="unit">
                                    @foreach (['minutes' => 'Minutes', 'hours' => 'Hours', 'days' => 'Days', 'weeks' => 'Weeks'] as $value => $label)
                                        <option value="{{ $value }}" @selected(old('unit', 'hours') === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                        </div>
                        @error('amount')<p class="field-error">{{ $message }}</p>@enderror
                        <input class="input" name="note" maxlength="120" placeholder="Reason (optional), e.g. trial, support" aria-label="Reason">
                        <div><button class="btn btn-soft btn-sm" type="submit"><x-icon name="clock" :size="16" /> Give access</button></div>
                        <small class="muted">Starts now and ends by itself. The user gets a notification. Time on the same plan is added after its current end.</small>
                    </form>

                    @if ($subscription)
                        <form method="POST" action="{{ route('admin.users.cancel', $user) }}" data-confirm="Cancel this user's plan now?">
                            @csrf @method('DELETE')
                            <button class="btn btn-ghost btn-sm danger-text" type="submit"><x-icon name="ban" :size="16" /> Cancel plan</button>
                        </form>
                    @endif

                    @if ($history->isNotEmpty())
                        <ul class="list">
                            @foreach ($history as $item)
                                <li>
                                    <span class="grow">
                                        <strong>{{ $item->planLabel() }}</strong>
                                        <small>{{ $item->starts_at->format($item->starts_at->diffInHours($item->ends_at) < 72 ? 'd M Y, h:i A' : 'd M Y') }} → {{ $item->ends_at->format($item->starts_at->diffInHours($item->ends_at) < 72 ? 'd M Y, h:i A' : 'd M Y') }}@if ($item->note) · {{ $item->note }}@endif</small>
                                    </span>
                                    <span class="pill {{ $item->status === 'active' && $item->ends_at->isFuture() ? 'pill-success' : '' }}">{{ $item->status === 'active' && $item->ends_at->isPast() ? 'ended' : $item->status }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>

            @if ($payments->isNotEmpty())
                <section class="panel">
                    <div class="panel-head"><h3><x-icon name="wallet" :size="18" /> Payments</h3></div>
                    <ul class="list">
                        @foreach ($payments as $item)
                            <li>
                                <a class="grow" href="{{ route('admin.payments.show', $item) }}"><strong>Rs {{ number_format($item->amount) }} · {{ $item->plan_name }}</strong><small>{{ $item->created_at->format('d M Y') }} · {{ $item->channelLabel() }}</small></a>
                                <span class="pill {{ $item->statusPill() }}">{{ $item->statusLabel() }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>

        <div class="stack">
            <section class="panel">
                <div class="panel-head"><h3><x-icon name="phone" :size="18" /> {{ $extraDevices->isNotEmpty() ? 'Devices' : 'Locked device' }}</h3></div>
                <div class="panel-body">
                    <dl class="kv">
                        <dt>Device</dt><dd>{{ $user->device_label ?? 'Not locked yet' }} @if ($deviceId)<span class="device-id">{{ $deviceId }}</span>@endif</dd>
                        @if ($user->device_flags > 0)<dt>Sharing caught</dt><dd><span class="pill pill-warning">{{ $user->device_flags }} time(s)</span> <small class="muted">its device cookie was used on another phone or browser</small></dd>@endif
                        <dt>Locked since</dt><dd>{{ $user->device_bound_at?->format('d M Y, h:i A') ?? '—' }}</dd>
                        <dt>Last login</dt><dd>{{ $user->last_login_at?->format('d M Y, h:i A') ?? '—' }}</dd>
                        <dt>Last IP</dt><dd>{{ $user->last_login_ip ?? '—' }}</dd>
                    </dl>
                    <form method="POST" action="{{ route('admin.users.device-reset', $user) }}" data-confirm="Unlink this device? The user will be signed out and the next login locks a new device.">
                        @csrf
                        <button class="btn btn-outline btn-sm" type="submit"><x-icon name="refresh" :size="16" /> Unlink device</button>
                    </form>
                    @if ($extraDevices->isNotEmpty())
                        <h4 class="sub-head">Also allowed ({{ $extraDevices->count() + ($user->device_hash ? 1 : 0) }} of {{ \App\Security\DeviceGuard::maxDevices($user) }} devices)</h4>
                        <ul class="list">
                            @foreach ($extraDevices as $extra)
                                <li>
                                    <span class="grow"><strong>{{ $extra->device_label ?? 'Device' }} <span class="device-id">{{ \App\Security\DeviceGuard::shortId($extra->device_hash) }}</span></strong><small>Approved {{ $extra->device_bound_at?->format('d M Y') }}{{ $extra->last_used_at ? ' · last login '.$extra->last_used_at->diffForHumans() : '' }}</small></span>
                                    <form method="POST" action="{{ route('admin.devices.remove', [$user, $extra]) }}" data-confirm="Remove this device? It is signed out right away.">
                                        @csrf @method('DELETE')
                                        <button class="btn btn-ghost btn-xs danger-text" type="submit">Remove</button>
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>

            <section class="panel">
                <div class="panel-head"><h3><x-icon name="shield" :size="18" /> Account controls</h3></div>
                <div class="panel-body action-grid">
                    @error('account')<p class="alert alert-danger">{{ $message }}</p>@enderror
                    @php $blocked = \App\Support\Admins::blockReason(auth()->user(), $user); @endphp
                    @if ($user->is(auth()->user()))
                        <p class="muted">This is your own account.</p>
                    @elseif ($blocked && $user->isAdmin())
                        <p class="muted"><x-icon name="shield" :size="16" /> {{ \App\Support\Admins::isOwner($user) ? 'Main admin.' : 'Admin.' }} {{ $blocked }}</p>
                    @else
                        <form method="POST" action="{{ route('admin.users.status', $user) }}" data-confirm="{{ $user->status === 'active' ? 'Suspend this account? They will be signed out immediately.' : 'Activate this account again?' }}">
                            @csrf
                            <input type="hidden" name="status" value="{{ $user->status === 'active' ? 'suspended' : 'active' }}">
                            <button class="btn btn-sm {{ $user->status === 'active' ? 'btn-danger-soft' : 'btn-success' }}" type="submit">
                                <x-icon :name="$user->status === 'active' ? 'ban' : 'check'" :size="16" /> {{ $user->status === 'active' ? 'Suspend account' : 'Activate account' }}
                            </button>
                        </form>
                        <form method="POST" action="{{ route('admin.users.role', $user) }}" data-confirm="{{ $user->isAdmin() ? 'Remove admin rights?' : 'Give this user full admin rights?' }}">
                            @csrf
                            <input type="hidden" name="role" value="{{ $user->isAdmin() ? 'user' : 'admin' }}">
                            <button class="btn btn-ghost btn-sm" type="submit"><x-icon name="shield" :size="16" /> {{ $user->isAdmin() ? 'Remove admin rights' : 'Make admin' }}</button>
                        </form>
                    @endif
                </div>
            </section>

            <section class="panel">
                <div class="panel-head"><h3><x-icon name="clock" :size="18" /> Recent activity</h3></div>
                <ul class="activity list">
                    @forelse ($activities as $activity)
                        <li class="{{ $activity->isWarning() ? 'is-warning' : '' }}">
                            <span class="activity-dot"></span>
                            <span class="activity-text">
                                <strong>{{ $activity->label() }}</strong>
                                <small>{{ $activity->device_label }} · {{ $activity->ip_address }}</small>
                            </span>
                            <time datetime="{{ $activity->created_at->toIso8601String() }}">{{ $activity->created_at->diffForHumans(null, true) }}</time>
                        </li>
                    @empty
                        <li class="muted">No activity yet.</li>
                    @endforelse
                </ul>
            </section>
        </div>
    </div>
@endsection
