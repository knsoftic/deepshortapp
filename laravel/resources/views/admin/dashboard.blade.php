@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
    <section class="welcome">
        <div>
            <p class="eyebrow">Admin panel</p>
            <h2>Good to see you, {{ strtok(auth()->user()->name, ' ') }}</h2>
            <p>Design templates, publish them for users and manage plans and devices — all from here.</p>
        </div>
        <div class="row">
            <a class="btn btn-light" href="{{ route('admin.templates.create') }}"><x-icon name="plus" :size="18" /> New template</a>
            <a class="btn btn-ghost" href="{{ route('admin.assets.index') }}"><x-icon name="upload" :size="18" /> Upload assets</a>
        </div>
    </section>

    <div class="stat-grid">
        @foreach ($stats as $stat)
            @php $tag = $stat['route'] ? 'a' : 'div'; @endphp
            <{{ $tag }} class="stat" @if ($stat['route']) href="{{ route($stat['route']) }}" @endif>
                <span class="stat-icon"><x-icon :name="$stat['icon']" :size="20" /></span>
                <span class="stat-value">{{ number_format($stat['value']) }}</span>
                <span class="stat-label">{{ $stat['label'] }}</span>
            </{{ $tag }}>
        @endforeach
    </div>

    @if ($pendingDevices || $drafts || $backup)
        <div class="attention">
            @if ($pendingDevices)
                <a href="{{ route('admin.devices.index') }}">
                    <span class="dot is-danger"></span>
                    {{ $pendingDevices }} device change {{ Str::plural('request', $pendingDevices) }} waiting for approval
                    <x-icon name="chevron-right" class="go" :size="18" />
                </a>
            @endif
            @if ($backup)
                <a href="{{ route('admin.backups.index') }}">
                    <span class="dot {{ $backup['failed'] || ! $backup['enabled'] || ! $backup['lastAt'] ? 'is-danger' : 'is-ok' }}"></span>
                    @if ($backup['failed'])
                        The last database backup failed — open Backups to see why
                    @elseif (! $backup['lastAt'])
                        No database backup yet{{ $backup['enabled'] ? ' — the first one runs tonight' : ' and daily backups are off' }}
                    @else
                        {{ $backup['count'] }} database {{ Str::plural('backup', $backup['count']) }} saved, last {{ \Illuminate\Support\Carbon::createFromTimestamp($backup['lastAt'])->diffForHumans() }}{{ $backup['enabled'] ? '' : ' (daily backups are off)' }}
                    @endif
                    <x-icon name="chevron-right" class="go" :size="18" />
                </a>
            @endif
            @if ($drafts)
                <a href="{{ route('admin.templates.index', ['status' => 'draft']) }}">
                    <span class="dot"></span>
                    {{ $drafts }} draft {{ Str::plural('template', $drafts) }} not live yet
                    <x-icon name="chevron-right" class="go" :size="18" />
                </a>
            @endif
        </div>
    @endif

    <div class="dash-grid">
        <section class="panel">
            <div class="panel-head">
                <h3><x-icon name="grid" :size="18" /> Recently edited templates</h3>
                <a href="{{ route('admin.templates.index') }}">All templates</a>
            </div>
            @if ($recentTemplates->isEmpty())
                <div class="empty">
                    <span class="empty-icon"><x-icon name="wand" :size="32" /></span>
                    <h3>No templates yet</h3>
                    <p>Create your first design — cards, posters, app screens, anything.</p>
                    <a class="btn btn-primary" href="{{ route('admin.templates.create') }}"><x-icon name="plus" :size="18" /> Create template</a>
                </div>
            @else
                <ul class="list">
                    @foreach ($recentTemplates as $template)
                        <li>
                            <img class="mini-thumb" src="{{ route('admin.templates.thumb', $template) }}?v={{ $template->version() }}" alt="" loading="lazy">
                            <span class="grow">
                                <strong>{{ $template->name }}</strong>
                                <small>{{ $template->category?->name ?? 'No category' }} · {{ $template->width }}×{{ $template->height }} · {{ $template->updated_at->diffForHumans() }}</small>
                            </span>
                            <span class="pill {{ $template->isPublished() ? 'pill-success' : '' }}">{{ $template->isPublished() ? 'Live' : 'Draft' }}</span>
                            <a class="btn btn-soft btn-xs" href="{{ route('admin.templates.edit', $template) }}"><x-icon name="edit" :size="15" /> Edit</a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="panel">
            <div class="panel-head">
                <h3><x-icon name="user" :size="18" /> Newest users</h3>
                <a href="{{ route('admin.users.index') }}">All users</a>
            </div>
            <ul class="list">
                @foreach ($recentUsers as $user)
                    <li>
                        <span class="avatar">{{ $user->initials() }}</span>
                        <a class="grow" href="{{ route('admin.users.show', $user) }}">
                            <strong>{{ $user->name }}</strong>
                            <small>{{ \App\Support\Phone::display($user->whatsapp) }}</small>
                        </a>
                        <small>{{ $user->created_at->diffForHumans(null, true) }}</small>
                    </li>
                @endforeach
            </ul>
        </section>
    </div>
@endsection
