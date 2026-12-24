@extends('layouts.app')

@section('title', 'Admins')

@section('content')
    <div class="page-head">
        <div>
            <h2>Admins</h2>
            <p>Admins can open this whole panel: templates, users, plans, payments and chat. Any admin can add another one. Only the main admin can remove or suspend other admins, and nobody can remove the main admin.</p>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head"><h3><x-icon name="plus" :size="18" /> Add an admin</h3></div>
        <form class="panel-body stack" method="POST" action="{{ route('admin.admins.store') }}" data-confirm="Give this account full admin rights?">
            @csrf
            <label class="field">
                <span class="label">Their WhatsApp number</span>
                <input class="input" type="tel" name="whatsapp" value="{{ old('whatsapp') }}" required maxlength="30" inputmode="tel" autocomplete="off" placeholder="03xx xxxxxxx">
                <small class="hint">They must sign up in the app first, with this number.</small>
                @error('whatsapp')<span class="field-error">{{ $message }}</span>@enderror
            </label>
            <div><button class="btn btn-primary btn-sm" type="submit"><x-icon name="shield" :size="16" /> Make admin</button></div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head"><h3><x-icon name="shield" :size="18" /> {{ $admins->count() }} {{ Str::plural('admin', $admins->count()) }}</h3></div>
        <ul class="list">
            @foreach ($admins as $admin)
                <li>
                    <span class="avatar">{{ $admin->initials() }}</span>
                    <a class="grow" href="{{ route('admin.users.show', $admin) }}">
                        <strong>{{ $admin->name }}
                            @if ($admin->id === $ownerId)<span class="pill pill-primary">Main admin</span>@endif
                            @if ($admin->is(auth()->user()))<span class="pill">You</span>@endif
                            @if (! $admin->isActive())<span class="pill pill-danger">Suspended</span>@endif
                        </strong>
                        <small>{{ \App\Support\Phone::display($admin->whatsapp) }} · {{ isset($lastSeen[$admin->id]) ? 'last login '.\Illuminate\Support\Carbon::parse($lastSeen[$admin->id])->diffForHumans() : 'no login yet' }}</small>
                    </a>
                    @if ($isOwner && $admin->id !== $ownerId)
                        <form method="POST" action="{{ route('admin.users.role', $admin) }}" data-confirm="Remove admin rights from {{ $admin->name }}?">
                            @csrf
                            <input type="hidden" name="role" value="user">
                            <button class="btn btn-ghost btn-xs danger-text" type="submit">Remove</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>
@endsection
