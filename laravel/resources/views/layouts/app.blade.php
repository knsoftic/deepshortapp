@extends('layouts.base')

@section('body-class', 'app-body')

@php
    $user = auth()->user();
    $nav = [
        ['route' => 'home', 'label' => 'Home', 'icon' => 'home'],
        ['route' => 'templates', 'label' => 'Templates', 'icon' => 'grid'],
        ['route' => 'designs', 'label' => 'My Designs', 'icon' => 'image'],
        ['route' => 'plans', 'label' => 'Plans', 'icon' => 'crown'],
        ['route' => 'account', 'label' => 'Account', 'icon' => 'user'],
    ];
@endphp

@section('body')
<div class="app">
    {{-- Desktop / tablet-landscape sidebar --}}
    <aside class="sidebar">
        <a class="brand" href="{{ route('home') }}">
            <img class="brand-logo" src="{{ asset('icons/icon-192.png') }}" alt="" width="36" height="36">
            <span class="brand-name">Deep Shot</span>
        </a>

        <a class="btn btn-primary btn-block side-create" href="{{ route('templates') }}">
            <x-icon name="plus" :size="20" /> Create new
        </a>

        <nav class="side-nav" aria-label="Main">
            @foreach ($nav as $item)
                <a href="{{ route($item['route']) }}" class="side-link {{ request()->routeIs($item['route']) ? 'is-active' : '' }}">
                    <x-icon :name="$item['icon']" :size="20" /> {{ $item['label'] }}
                </a>
            @endforeach
        </nav>

        <div class="side-user">
            <span class="avatar">{{ $user->initials() }}</span>
            <span class="side-user-text">
                <strong>{{ $user->name }}</strong>
                <small>{{ $user->email }}</small>
            </span>
        </div>
    </aside>

    <div class="main">
        <header class="topbar">
            <a class="topbar-logo" href="{{ route('home') }}" aria-label="Deep Shot home">
                <img src="{{ asset('icons/icon-192.png') }}" alt="" width="32" height="32">
            </a>
            <h1 class="topbar-title">@yield('title')</h1>

            <div class="menu" data-menu>
                <button type="button" class="icon-btn" data-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-label="More options">
                    <x-icon name="more" />
                </button>
                <div class="menu-panel" role="menu" hidden>
                    <div class="menu-user">
                        <span class="avatar">{{ $user->initials() }}</span>
                        <span>
                            <strong>{{ $user->name }}</strong>
                            <small>{{ $user->email }}</small>
                        </span>
                    </div>
                    <a role="menuitem" href="{{ route('account') }}"><x-icon name="settings" :size="18" /> Account settings</a>
                    <a role="menuitem" href="{{ route('plans') }}"><x-icon name="crown" :size="18" /> Plans</a>
                    <button type="button" role="menuitem" data-install hidden><x-icon name="download" :size="18" /> Install app</button>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" role="menuitem" class="is-danger"><x-icon name="logout" :size="18" /> Log out</button>
                    </form>
                </div>
            </div>
        </header>

        <main class="content">
            @include('partials.flash')
            @yield('content')
        </main>
    </div>

    {{-- Mobile bottom navigation --}}
    <nav class="bottom-nav" aria-label="Main">
        <a href="{{ route('home') }}" class="{{ request()->routeIs('home') ? 'is-active' : '' }}"><x-icon name="home" /><span>Home</span></a>
        <a href="{{ route('templates') }}" class="{{ request()->routeIs('templates') ? 'is-active' : '' }}"><x-icon name="grid" /><span>Templates</span></a>
        <a href="{{ route('templates') }}" class="bottom-create" aria-label="Create new"><x-icon name="plus" :size="26" /></a>
        <a href="{{ route('designs') }}" class="{{ request()->routeIs('designs') ? 'is-active' : '' }}"><x-icon name="image" /><span>Designs</span></a>
        <a href="{{ route('account') }}" class="{{ request()->routeIs('account') ? 'is-active' : '' }}"><x-icon name="user" /><span>Account</span></a>
    </nav>
</div>

@include('partials.ios-install')
@endsection
