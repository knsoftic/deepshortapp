@extends('layouts.app')

@section('title', 'Backups')

@php
    $kb = fn (int $bytes) => match (true) {
        $bytes >= 1073741824 => number_format($bytes / 1073741824, 1).' GB',
        $bytes >= 1048576 => number_format($bytes / 1048576, 1).' MB',
        default => number_format(max(1, $bytes) / 1024, 0).' KB',
    };
    $pk = fn (string $utc) => \Illuminate\Support\Carbon::createFromFormat('H:i', $utc, 'UTC')->setTimezone('Asia/Karachi')->format('g A');
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h2>Database backups</h2>
            <p>A compressed copy of the whole database (users, plans, payments, templates, settings, chats) is saved on the server every day. Only you, the main admin, can see, download or delete them. Pictures, fonts and other uploaded files are not inside; for templates with all their files use Templates → Export all.</p>
        </div>
        <form method="POST" action="{{ route('admin.backups.store') }}" data-busy-form>
            @csrf
            <button class="btn btn-primary" type="submit" data-busy-label="Backing up…"><x-icon name="save" :size="18" /> Back up now</button>
        </form>
    </div>

    @if ($errors->any())<p class="alert alert-danger">{{ $errors->first() }}</p>@endif
    @if ($lastError && $lastErrorAt > $lastAt)
        <p class="alert alert-danger"><x-icon name="alert" :size="18" /> The last backup ({{ \Illuminate\Support\Carbon::createFromTimestamp($lastErrorAt)->diffForHumans() }}) failed: {{ $lastError }}</p>
    @endif

    <div class="grid-2 backup-top">
        <section class="panel">
            <div class="panel-head"><h3><x-icon name="settings" :size="18" /> Automatic backups</h3>
                <span class="pill {{ $enabled ? 'pill-success' : '' }}">{{ $enabled ? 'On' : 'Off' }}</span>
            </div>
            <form class="panel-body" method="POST" action="{{ route('admin.backups.settings') }}">
                @csrf @method('PUT')
                <label class="switch"><input type="checkbox" name="enabled" value="1" @checked($enabled)><span class="switch-track"></span> Back up every day</label>
                <label class="setting">
                    <span class="setting-label">Time</span>
                    <select class="select" name="time">
                        @foreach (range(0, 23) as $h)
                            @php $t = sprintf('%02d:00', $h); @endphp
                            <option value="{{ $t }}" @selected($t === $time)>{{ $pk($t) }} Pakistan time ({{ $t }} server time)</option>
                        @endforeach
                    </select>
                    <span class="setting-help">Pick a quiet hour. Needs the every-minute cron job (it is set on this site).</span>
                </label>
                <label class="setting">
                    <span class="setting-label">Keep</span>
                    <select class="select" name="keep">
                        @foreach (\App\Services\Backups::KEEP as $n)
                            <option value="{{ $n }}" @selected($n === $keep)>The newest {{ $n }} backups</option>
                        @endforeach
                    </select>
                    <span class="setting-help">Older ones are deleted by themselves to save server space.</span>
                </label>
                <div><button class="btn btn-soft" type="submit">Save</button></div>
            </form>
        </section>

        <section class="panel">
            <div class="panel-head"><h3><x-icon name="layers" :size="18" /> Space</h3></div>
            <div class="panel-body backup-stats">
                <div><strong>{{ count($backups) }}</strong><small>{{ count($backups) === 1 ? 'backup' : 'backups' }} saved</small></div>
                <div><strong>{{ $kb($total) }}</strong><small>used by backups</small></div>
                <div><strong>{{ $free === null ? '—' : $kb($free) }}</strong><small>free on the server</small></div>
                <div><strong>{{ $lastAt ? \Illuminate\Support\Carbon::createFromTimestamp($lastAt)->diffForHumans() : 'Never' }}</strong><small>last backup</small></div>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head"><h3><x-icon name="download" :size="18" /> Saved backups</h3>
            <span class="muted small">{{ count($backups) }} on the server</span>
        </div>
        @if ($backups === [])
            <p class="panel-body muted">No backups yet. Press “Back up now” to make the first one.</p>
        @else
            <form id="backup-bulk" method="POST" action="{{ route('admin.backups.destroy-many') }}" class="bulk-bar backup-bulk" data-bulk data-confirm="Delete the ticked backups? This cannot be undone.">
                @csrf @method('DELETE')
                <label class="bulk-all"><input type="checkbox" data-bulk-all> Select all</label>
                <span class="muted grow" data-bulk-count>Tick backups to delete several at once</span>
                <button class="btn btn-danger btn-xs" type="submit" data-bulk-btn><x-icon name="trash" :size="15" /> Delete selected</button>
            </form>
            <ul class="list">
                @foreach ($backups as $b)
                    <li data-bulk-row>
                        <input class="backup-check" type="checkbox" name="names[]" value="{{ $b['name'] }}" form="backup-bulk" data-bulk-item aria-label="Select the backup of {{ \Illuminate\Support\Carbon::createFromTimestamp($b['at'])->setTimezone('Asia/Karachi')->format('d M Y, g:i A') }}">
                        <span class="grow">
                            <strong>{{ \Illuminate\Support\Carbon::createFromTimestamp($b['at'])->setTimezone('Asia/Karachi')->format('d M Y, g:i A') }}</strong>
                            <small>{{ $kb($b['size']) }} · {{ $b['manual'] ? 'made by hand' : 'automatic' }} · {{ $b['name'] }}</small>
                        </span>
                        <a class="btn btn-soft btn-sm" href="{{ route('admin.backups.download', $b['name']) }}"><x-icon name="download" :size="16" /> Download</a>
                        <form method="POST" action="{{ route('admin.backups.destroy', $b['name']) }}" class="inline-form" data-confirm="Delete the backup of {{ \Illuminate\Support\Carbon::createFromTimestamp($b['at'])->setTimezone('Asia/Karachi')->format('d M Y, g:i A') }}? This cannot be undone.">
                            @csrf @method('DELETE')
                            <button class="btn btn-ghost btn-sm danger-text" type="submit" title="Delete" aria-label="Delete this backup"><x-icon name="trash" :size="16" /></button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="panel">
        <div class="panel-head"><h3><x-icon name="refresh" :size="18" /> Putting a backup back</h3></div>
        <ol class="panel-body steps">
            <li>Download the backup you want (a <code>.sql.gz</code> file). Keep downloaded backups somewhere private: they hold every account's data.</li>
            <li>cPanel → phpMyAdmin → click the site's database → <strong>Import</strong> → choose the file → <strong>Import</strong>. It replaces the tables with the ones in the backup.</li>
            <li>Users stay logged out until they log in again. Ask your developer if you are not sure.</li>
        </ol>
    </section>
@endsection
