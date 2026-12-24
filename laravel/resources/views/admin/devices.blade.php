@extends('layouts.app')

@section('title', 'Device requests')

@section('content')
    <div class="page-head">
        <div>
            <h2>Device change requests</h2>
            <p>When someone signs in on a new phone or computer, their account stays locked there until you approve it here: either move the account to the new device, or let them use both (up to {{ $maxDevices }} devices, {{ \App\Security\DeviceGuard::maxDevices(auth()->user()) }} for admins).</p>
        </div>
    </div>

    @if ($pending->isEmpty())
        <div class="empty">
            <span class="empty-icon"><x-icon name="check" :size="32" /></span>
            <h3>All clear</h3>
            <p>No requests waiting.</p>
        </div>
    @else
        <div class="grid-2">
            @foreach ($pending as $request)
                <article class="request-card">
                    <div class="row">
                        <span class="avatar">{{ $request->user->initials() }}</span>
                        <a class="grow" href="{{ route('admin.users.show', $request->user) }}">
                            <strong>{{ $request->user->name }}</strong><br>
                            <small class="muted">{{ \App\Support\Phone::display($request->user->whatsapp) }}</small>
                        </a>
                    </div>
                    <div class="request-devices">
                        <div><span class="pill {{ $request->type === 'add' ? 'pill-primary' : 'pill-warning' }}">{{ $request->typeLabel() }}</span></div>
                        <div><x-icon name="phone" :size="18" /> Current: {{ $request->user->device_label ?? 'none' }} <span class="device-id">{{ $shortId($request->user->device_hash) }}</span>@foreach ($request->user->extraDevices as $extra), {{ $extra->device_label }} <span class="device-id">{{ $shortId($extra->device_hash) }}</span>@endforeach</div>
                        <div><x-icon name="chevron-right" :size="18" /> New: <strong>{{ $request->device_label }}</strong> <span class="device-id">{{ $shortId($request->device_hash) }}</span> <small>{{ $request->ip_address }} · {{ $request->created_at->diffForHumans() }}</small></div>
                    </div>
                    <div class="row">
                        @php $limit = \App\Security\DeviceGuard::maxDevices($request->user); $full = \App\Security\DeviceGuard::deviceCount($request->user) >= $limit; @endphp
                        @if ($limit > 1)
                            <form method="POST" action="{{ route('admin.devices.approve', $request) }}" class="inline-form" data-confirm="Let {{ $request->user->name }} use {{ $request->device_label }} as well? Both devices will work.">
                                @csrf
                                <input type="hidden" name="as" value="add">
                                <button class="btn {{ $request->type === 'add' ? 'btn-success' : 'btn-soft' }} btn-sm" type="submit" @disabled($full) @if ($full) title="Already {{ $limit }} devices" @endif><x-icon name="plus" :size="16" /> Allow both</button>
                            </form>
                        @endif
                        <form method="POST" action="{{ route('admin.devices.approve', $request) }}" class="inline-form" data-confirm="Move {{ $request->user->name }} to {{ $request->device_label }}? The old device will be signed out.">
                            @csrf
                            <input type="hidden" name="as" value="move">
                            <button class="btn {{ $request->type === 'add' ? 'btn-soft' : 'btn-success' }} btn-sm" type="submit"><x-icon name="check" :size="16" /> Move</button>
                        </form>
                        <form method="POST" action="{{ route('admin.devices.reject', $request) }}" class="inline-form">
                            @csrf
                            <button class="btn btn-ghost btn-sm danger-text" type="submit"><x-icon name="x" :size="16" /> Reject</button>
                        </form>
                    </div>
                </article>
            @endforeach
        </div>
    @endif

    @if ($recent->isNotEmpty())
        <section class="panel">
            <div class="panel-head"><h3><x-icon name="clock" :size="18" /> Recently handled</h3></div>
            <ul class="list">
                @foreach ($recent as $request)
                    <li>
                        <span class="grow">
                            <strong>{{ $request->user?->name ?? 'Deleted user' }}</strong>
                            <small>{{ $request->device_label }} {{ $shortId($request->device_hash) }} · {{ $request->resolved_at?->diffForHumans() }}</small>
                        </span>
                        <span class="pill {{ $request->status === 'approved' ? 'pill-success' : 'pill-danger' }}">{{ ucfirst($request->status) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection
