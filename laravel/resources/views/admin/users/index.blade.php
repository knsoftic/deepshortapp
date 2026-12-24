@extends('layouts.app')

@section('title', 'Users')

@section('content')
    <div class="page-head">
        <div>
            <h2>Users</h2>
            <p>Plans, devices and account status for everyone who signed up.</p>
        </div>
    </div>

    <form class="toolbar" method="GET">
        <label class="search grow">
            <x-icon name="search" :size="18" />
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search by name or WhatsApp" aria-label="Search users">
        </label>
        @if ($filter)<input type="hidden" name="filter" value="{{ $filter }}">@endif
    </form>

    <nav class="tabs" aria-label="Filter">
        @foreach (['' => 'Everyone', 'subscribed' => 'Subscribed', 'free' => 'Free', 'suspended' => 'Suspended', 'admins' => 'Admins'] as $key => $label)
            <a href="{{ route('admin.users.index', array_filter(['filter' => $key, 'q' => $search])) }}" class="{{ (string) $filter === (string) $key ? 'is-active' : '' }}">{{ $label }}</a>
        @endforeach
    </nav>

    @if ($users->isEmpty())
        <div class="empty">
            <span class="empty-icon"><x-icon name="user" :size="32" /></span>
            <h3>No users found</h3>
        </div>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>User</th><th>Plan</th><th>Device</th><th>Last login</th><th></th></tr>
                </thead>
                <tbody>
                    @foreach ($users as $user)
                        @php $plan = $user->activeSubscription(); @endphp
                        <tr>
                            <td>
                                <span class="who">
                                    <span class="avatar">{{ $user->initials() }}</span>
                                    <span>
                                        <strong>{{ $user->name }}
                                            @if ($user->isAdmin())<span class="pill pill-primary">Admin</span>@endif
                                            @if ($user->status === 'suspended')<span class="pill pill-danger">Suspended</span>@endif
                                            @if ($user->device_flags > 0)<span class="pill pill-warning" title="Its device cookie was used on another phone or browser">Shared ×{{ $user->device_flags }}</span>@endif
                                        </strong>
                                        <small>{{ \App\Support\Phone::display($user->whatsapp) }}</small>
                                    </span>
                                </span>
                            </td>
                            <td>
                                @if ($plan)
                                    <span class="pill pill-success">{{ $plan->planLabel() }}</span>
                                    <small class="muted">{{ $plan->daysLeft() }}d left</small>
                                @else
                                    <span class="pill">Free</span>
                                @endif
                            </td>
                            <td class="small">{{ $user->device_label ?? '—' }}</td>
                            <td class="small">{{ $user->last_login_at?->diffForHumans() ?? 'Never' }}</td>
                            <td class="num"><a class="btn btn-soft btn-xs" href="{{ route('admin.users.show', $user) }}">Manage</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $users->links() }}
    @endif
@endsection
