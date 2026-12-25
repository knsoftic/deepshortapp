@extends('layouts.base')

@section('body-class', 'app-body')

@php
    $user = auth()->user();
    $inAdmin = request()->routeIs('admin.*');
    $brand = $site['brand.name'] ?? 'Deep Shot';
    $unreadNotices = $inAdmin ? false : \App\Models\UserNotice::for($user)->where('id', '>', (int) $user->notice_seen_id)->exists();
    $popupNotice = ($inAdmin || request()->routeIs('studio.*', 'notifications', 'chat')) ? null
        : \App\Models\UserNotice::for($user)->where('popup', true)->where('id', '>', (int) $user->popup_seen_id)->latest('id')->first();

    $nav = $inAdmin ? [
        ['route' => 'admin.dashboard', 'match' => 'admin.dashboard', 'label' => 'Dashboard', 'icon' => 'home'],
        ['route' => 'admin.templates.index', 'match' => 'admin.templates.*', 'label' => 'Templates', 'icon' => 'grid'],
        ['route' => 'admin.assets.index', 'match' => 'admin.assets.*', 'label' => 'Assets', 'icon' => 'image'],
        ['route' => 'admin.categories.index', 'match' => 'admin.categories.*', 'label' => 'Categories', 'icon' => 'sparkle'],
        ['route' => 'admin.users.index', 'match' => 'admin.users.*', 'label' => 'Users', 'icon' => 'user'],
        ['route' => 'admin.admins', 'match' => 'admin.admins*', 'label' => 'Admins', 'icon' => 'shield'],
        ['route' => 'admin.plans.index', 'match' => 'admin.plans.*', 'label' => 'Plans', 'icon' => 'crown'],
        ['route' => 'admin.payments.index', 'match' => 'admin.payments.*|admin.payment-settings.*', 'label' => 'Payments', 'icon' => 'wallet', 'badge' => $pendingPaymentCount ?? 0],
        ['route' => 'admin.chat.index', 'match' => 'admin.chat.*', 'label' => 'Chat', 'icon' => 'chat', 'badge' => $unreadChatCount ?? 0],
        ['route' => 'admin.devices.index', 'match' => 'admin.devices.*', 'label' => 'Device requests', 'icon' => 'phone', 'badge' => $pendingDeviceCount ?? 0],
        ['route' => 'admin.notifications', 'match' => 'admin.notifications', 'label' => 'Notifications', 'icon' => 'bell'],
        ['route' => 'admin.settings.index', 'match' => 'admin.settings.*', 'label' => 'Site settings', 'icon' => 'settings'],
        ...(\App\Support\Admins::isOwner($user) ? [['route' => 'admin.backups.index', 'match' => 'admin.backups.*', 'label' => 'Backups', 'icon' => 'save']] : []),
    ] : [
        ['route' => 'home', 'match' => 'home', 'label' => 'Home', 'icon' => 'home'],
        ['route' => 'templates', 'match' => 'templates|studio.*', 'label' => \App\Support\Settings::word(), 'icon' => 'grid'],
        ['route' => 'designs', 'match' => 'designs', 'label' => 'My Designs', 'icon' => 'image'],
        ['route' => 'plans', 'match' => 'plans', 'label' => 'Plans', 'icon' => 'crown'],
        ['route' => 'account', 'match' => 'account', 'label' => 'Account', 'icon' => 'user'],
    ];

    $bottom = $inAdmin ? [
        ['route' => 'admin.dashboard', 'match' => 'admin.dashboard', 'label' => 'Home', 'icon' => 'home'],
        ['route' => 'admin.templates.index', 'match' => 'admin.templates.*', 'label' => 'Templates', 'icon' => 'grid'],
        'create',
        ['route' => 'admin.users.index', 'match' => 'admin.users.*', 'label' => 'Users', 'icon' => 'user'],
        ['route' => 'admin.payments.index', 'match' => 'admin.payments.*|admin.payment-settings.*', 'label' => 'Payments', 'icon' => 'wallet'],
    ] : [
        ['route' => 'home', 'match' => 'home', 'label' => 'Home', 'icon' => 'home'],
        ['route' => 'templates', 'match' => 'templates|studio.*', 'label' => \App\Support\Settings::word(), 'icon' => 'grid'],
        'create',
        ['route' => 'designs', 'match' => 'designs', 'label' => 'Designs', 'icon' => 'image'],
        ['route' => 'account', 'match' => 'account', 'label' => 'Account', 'icon' => 'user'],
    ];

    $createRoute = $inAdmin ? route('admin.templates.create') : route('templates');
    $isActive = fn (string $match) => request()->routeIs(...explode('|', $match));
@endphp

@if ($inAdmin)
    @push('head')<link rel="stylesheet" href="@asset('assets/css/admin.css')">@endpush
@endif

@section('body')
<div class="app {{ $inAdmin ? 'is-admin' : '' }}" @if ($user->isAdmin()) data-admin-live="{{ route('admin.alerts.live') }}" data-alert-last="{{ (int) \App\Models\AdminAlert::max('id') }}" @endif>
    {{-- Desktop / tablet-landscape sidebar --}}
    <aside class="sidebar">
        <a class="brand" href="{{ $inAdmin ? route('admin.dashboard') : route('home') }}">
            <img class="brand-logo" src="{{ asset('brand/mark.png') }}" alt="" width="34" height="34">
            <x-wordmark class="brand-name" :name="$brand" />
            @if ($inAdmin)<span class="admin-tag">Admin</span>@endif
        </a>

        <a class="btn btn-primary btn-block side-create" href="{{ $createRoute }}">
            <x-icon name="plus" :size="20" /> {{ $inAdmin ? 'New template' : 'Create new' }}
        </a>

        <nav class="side-nav" aria-label="Main">
            @foreach ($nav as $item)
                <a href="{{ route($item['route']) }}" class="side-link {{ $isActive($item['match']) ? 'is-active' : '' }}">
                    <x-icon :name="$item['icon']" :size="20" /> <span>{{ $item['label'] }}</span>
                    @if ($item['route'] === 'admin.chat.index')<span class="count-badge" data-chat-count @if (empty($item['badge'])) hidden @endif>{{ $item['badge'] ?? 0 }}</span>
                    @elseif (! empty($item['badge']))<span class="count-badge">{{ $item['badge'] }}</span>@endif
                </a>
            @endforeach
        </nav>

        @if ($user->isAdmin())
            <a class="side-switch" href="{{ $inAdmin ? route('home') : route('admin.dashboard') }}">
                <x-icon :name="$inAdmin ? 'arrow-left' : 'shield'" :size="18" />
                {{ $inAdmin ? 'Back to app' : 'Admin panel' }}
            </a>
        @endif

        <div class="side-user">
            <span class="avatar">{{ $user->initials() }}</span>
            <span class="side-user-text">
                <strong>{{ $user->name }}</strong>
                <small>{{ \App\Support\Phone::display($user->whatsapp) }}</small>
            </span>
        </div>
    </aside>

    <div class="main">
        <header class="topbar">
            <a class="topbar-logo" href="{{ $inAdmin ? route('admin.dashboard') : route('home') }}" aria-label="{{ $brand }} home">
                <img src="{{ asset('brand/mark.png') }}" alt="" width="30" height="30">
            </a>
            <h1 class="topbar-title">@if (request()->routeIs('home', 'admin.dashboard'))<x-wordmark :name="$brand" />@else @yield('title') @endif</h1>
            @yield('topbar-actions')
            @unless ($inAdmin)
                <a class="icon-btn topbar-bell" href="{{ route('notifications') }}" aria-label="Notifications{{ $unreadNotices ? ' (new)' : '' }}">
                    <x-icon name="bell" />@if ($unreadNotices)<span class="bell-dot" aria-hidden="true"></span>@endif
                </a>
            @endunless

            <div class="menu" data-menu>
                <button type="button" class="icon-btn" data-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-label="More options">
                    <x-icon name="more" />
                </button>
                <div class="menu-panel" role="menu" hidden>
                    <div class="menu-user">
                        <span class="avatar">{{ $user->initials() }}</span>
                        <span>
                            <strong>{{ $user->name }}</strong>
                            <small>{{ \App\Support\Phone::display($user->whatsapp) }}</small>
                        </span>
                    </div>
                    @if ($user->isAdmin())
                        @if ($inAdmin)
                            <a role="menuitem" href="{{ route('home') }}"><x-icon name="arrow-left" :size="18" /> Back to app</a>
                            <a role="menuitem" href="{{ route('admin.categories.index') }}"><x-icon name="sparkle" :size="18" /> Categories</a>
                            <a role="menuitem" href="{{ route('admin.ai-settings.edit') }}"><x-icon name="wand" :size="18" /> AI settings</a>
                            <a role="menuitem" href="{{ route('admin.admins') }}"><x-icon name="shield" :size="18" /> Admins</a>
                            <a role="menuitem" href="{{ route('admin.chat.index') }}"><x-icon name="chat" :size="18" /> Chat</a>
                            <a role="menuitem" href="{{ route('admin.notifications') }}"><x-icon name="bell" :size="18" /> Notifications</a>
                            <a role="menuitem" href="{{ route('admin.payments.index') }}"><x-icon name="wallet" :size="18" /> Payments</a>
                            <a role="menuitem" href="{{ route('admin.plans.index') }}"><x-icon name="crown" :size="18" /> Plans</a>
                            <a role="menuitem" href="{{ route('admin.assets.index') }}"><x-icon name="image" :size="18" /> Assets</a>
                            <a role="menuitem" href="{{ route('admin.devices.index') }}"><x-icon name="phone" :size="18" /> Device requests</a>
                            <a role="menuitem" href="{{ route('admin.settings.index') }}"><x-icon name="settings" :size="18" /> Site settings</a>
                            @if (\App\Support\Admins::isOwner($user))
                                <a role="menuitem" href="{{ route('admin.backups.index') }}"><x-icon name="save" :size="18" /> Backups</a>
                            @endif
                        @else
                            <a role="menuitem" href="{{ route('admin.dashboard') }}"><x-icon name="shield" :size="18" /> Admin panel</a>
                        @endif
                    @endif
                    <a role="menuitem" href="{{ route('notifications') }}"><x-icon name="bell" :size="18" /> Notifications</a>
                    <a role="menuitem" href="{{ route('account') }}"><x-icon name="user" :size="18" /> Account settings</a>
                    <a role="menuitem" href="{{ route('plans') }}"><x-icon name="crown" :size="18" /> Plans</a>
                    <button type="button" role="menuitem" data-install hidden><x-icon name="download" :size="18" /> Install app</button>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" role="menuitem" class="is-danger"><x-icon name="logout" :size="18" /> Log out</button>
                    </form>
                </div>
            </div>
        </header>

        <main class="content @yield('content-class')">
            @if (! $inAdmin && ($site['banner.enabled'] ?? false) && ($site['banner.text'] ?? ''))
                <div class="alert alert-{{ $site['banner.tone'] ?? 'info' }} site-banner" role="status">
                    <x-icon name="sparkle" :size="18" /> <span>{{ $site['banner.text'] }}</span>
                </div>
            @endif
            @include('partials.flash')
            @yield('content')
        </main>
    </div>

    {{-- Mobile bottom navigation --}}
    @unless ($inAdmin || request()->routeIs('chat', 'studio.*'))
        <x-contact-button :chat="($site['contact.chat'] ?? '0') === '1'" />
    @endunless

    <nav class="bottom-nav" aria-label="Main">
        @foreach ($bottom as $item)
            @if ($item === 'create')
                <a href="{{ $createRoute }}" class="bottom-create" aria-label="{{ $inAdmin ? 'New template' : 'Create new' }}"><x-icon name="plus" :size="26" /></a>
            @else
                <a href="{{ route($item['route']) }}" class="{{ $isActive($item['match']) ? 'is-active' : '' }}"><x-icon :name="$item['icon']" /><span>{{ $item['label'] }}</span></a>
            @endif
        @endforeach
    </nav>
</div>

@if ($popupNotice)
    @include('partials.notice-popup', ['notice' => $popupNotice])
@endif
<div class="live-toasts" data-live-toasts aria-live="polite"></div>
@include('partials.install-sheet', ['auto' => ! request()->routeIs('studio.*', 'admin.*')])
@include('partials.push-prompt', ['auto' => ! request()->routeIs('studio.*', 'notifications', 'admin.notifications')])
@push('scripts')<script src="@asset('assets/js/push.js')" defer></script>@endpush
@endsection
