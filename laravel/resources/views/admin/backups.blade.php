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
            <h2>Backups</h2>
            <p>A compressed copy of the whole database (users, plans, payments, templates, settings, chats) is saved every day, and a zip of all uploaded files (pictures, fonts, chat files, receipts) every day or every week. Only you, the main admin, can see, download or delete them. Turn on the off-site copy below so a copy also lives outside this server.</p>
        </div>
        <div class="page-actions">
            <form method="POST" action="{{ route('admin.backups.files') }}" data-busy-form>
                @csrf
                <button class="btn btn-soft" type="submit" data-busy-label="Zipping files…"><x-icon name="image" :size="18" /> Back up files now</button>
            </form>
            <form method="POST" action="{{ route('admin.backups.store') }}" data-busy-form>
                @csrf
                <button class="btn btn-primary" type="submit" data-busy-label="Backing up…"><x-icon name="save" :size="18" /> Back up database now</button>
            </form>
        </div>
    </div>

    @if ($errors->any())<p class="alert alert-danger">{{ $errors->first() }}</p>@endif
    @if ($lastError && $lastErrorAt > $lastAt)
        <p class="alert alert-danger"><x-icon name="alert" :size="18" /> The last backup ({{ \Illuminate\Support\Carbon::createFromTimestamp($lastErrorAt)->diffForHumans() }}) failed: {{ $lastError }}</p>
    @endif
    @if ($filesError && $filesErrorAt > $filesAt)
        <p class="alert alert-danger"><x-icon name="alert" :size="18" /> The last files backup ({{ \Illuminate\Support\Carbon::createFromTimestamp($filesErrorAt)->diffForHumans() }}) failed: {{ $filesError }}</p>
    @endif
    @if ($offsite['on'] && $offsiteError && $offsiteErrorAt > $offsiteAt)
        <p class="alert alert-danger"><x-icon name="alert" :size="18" /> The last off-site copy ({{ \Illuminate\Support\Carbon::createFromTimestamp($offsiteErrorAt)->diffForHumans() }}) failed: {{ $offsiteError }}</p>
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
                <label class="setting">
                    <span class="setting-label">Files backup (pictures, fonts, chat files, receipts)</span>
                    <select class="select" name="files">
                        @foreach (\App\Services\Backups::FILES_MODES as $mode => $label)
                            <option value="{{ $mode }}" @selected($mode === $filesMode)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <span class="setting-help">Runs 30 minutes after the database backup. Only the newest {{ \App\Services\Backups::FILES_KEEP }} files backups stay on the server (they can be big).</span>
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
                <div><strong>{{ $lastAt ? \Illuminate\Support\Carbon::createFromTimestamp($lastAt)->diffForHumans() : 'Never' }}</strong><small>last database backup</small></div>
                <div><strong>{{ $filesAt ? \Illuminate\Support\Carbon::createFromTimestamp($filesAt)->diffForHumans() : 'Never' }}</strong><small>last files backup</small></div>
                <div><strong>{{ $offsite['on'] ? ($offsiteAt ? \Illuminate\Support\Carbon::createFromTimestamp($offsiteAt)->diffForHumans() : 'Not yet') : 'Off' }}</strong><small>last off-site copy</small></div>
            </div>
        </section>
    </div>

    <section class="panel" id="offsite">
        <div class="panel-head"><h3><x-icon name="globe" :size="18" /> Off-site copy (cloud storage)</h3>
            <span class="pill {{ $offsite['on'] && $offsiteReady ? 'pill-success' : '' }}">{{ $offsite['on'] && $offsiteReady ? 'On' : 'Off' }}</span>
        </div>
        <form class="panel-body offsite-form" method="POST" action="{{ route('admin.backups.offsite') }}" autocomplete="off">
            @csrf @method('PUT')
            <p class="muted">If this server is lost, these copies are your way back. Works with Cloudflare R2, Backblaze B2, Wasabi, Amazon S3 and other S3-compatible storage. Make a bucket there and a key that may write to it, then fill this in. The secret key and the password are saved encrypted and never shown again.</p>
            @error('offsite')<p class="alert alert-danger">{{ $message }}</p>@enderror

            <label class="switch"><input type="checkbox" name="on" value="1" @checked(old('on', $offsite['on']))><span class="switch-track"></span> Copy every new backup there</label>

            <div class="form-grid">
                <label class="setting">
                    <span class="setting-label">Storage company</span>
                    <select class="select" name="provider" data-offsite-provider>
                        @foreach (\App\Services\OffsiteBackup::PROVIDERS as $key => [$label, $example, $region])
                            <option value="{{ $key }}" data-example="{{ $example }}" data-region="{{ $region }}" @selected(old('provider', $offsite['provider']) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="setting">
                    <span class="setting-label">Storage address (S3 endpoint)</span>
                    <input class="input" name="endpoint" value="{{ old('endpoint', $offsite['endpoint']) }}" maxlength="200" required inputmode="url" placeholder="https://…" data-offsite-endpoint>
                    @error('endpoint')<span class="field-error">{{ $message }}</span>@enderror
                </label>
                <label class="setting">
                    <span class="setting-label">Bucket name</span>
                    <input class="input" name="bucket" value="{{ old('bucket', $offsite['bucket']) }}" maxlength="63" required placeholder="deepshot-backups">
                    @error('bucket')<span class="field-error">{{ $message }}</span>@enderror
                </label>
                <label class="setting">
                    <span class="setting-label">Region <small class="muted">(empty = automatic)</small></span>
                    <input class="input" name="region" value="{{ old('region', $offsite['region']) }}" maxlength="40" placeholder="auto" data-offsite-region>
                    @error('region')<span class="field-error">{{ $message }}</span>@enderror
                </label>
                <label class="setting">
                    <span class="setting-label">Access key ID</span>
                    <input class="input" name="key_id" value="{{ old('key_id', $offsite['key_id']) }}" maxlength="128" required spellcheck="false">
                    @error('key_id')<span class="field-error">{{ $message }}</span>@enderror
                </label>
                <label class="setting">
                    <span class="setting-label">Secret key</span>
                    <input class="input" type="password" name="secret" maxlength="200" autocomplete="new-password" placeholder="{{ $offsite['has_secret'] ? 'Saved — type only to change it' : '' }}" @required(! $offsite['has_secret'])>
                    @error('secret')<span class="field-error">{{ $message }}</span>@enderror
                </label>
                <label class="setting">
                    <span class="setting-label">Folder in the bucket</span>
                    <input class="input" name="prefix" value="{{ old('prefix', $offsite['prefix']) }}" maxlength="60">
                </label>
                <label class="setting">
                    <span class="setting-label">Keep off-site</span>
                    <select class="select" name="keep">
                        @foreach (\App\Services\OffsiteBackup::KEEP as $n)
                            <option value="{{ $n }}" @selected((int) old('keep', $offsite['keep']) === $n)>The newest {{ $n }} database backups</option>
                        @endforeach
                    </select>
                    <span class="setting-help">Files backups: the newest {{ max(2, intdiv($offsite['keep'], 7)) }}.</span>
                </label>
            </div>

            <fieldset class="offsite-lock">
                <legend><x-icon name="lock" :size="16" /> Lock the copies with a password <small class="muted">(recommended)</small></legend>
                @if ($canLock)
                    <p class="muted small">Copies sent off-site and files backups become password-locked zip files (AES-256) that open with 7-Zip or WinRAR. Write the password down somewhere safe: without it the copies cannot be opened. {{ $offsite['has_password'] ? 'A password is saved.' : 'No password yet.' }}</p>
                    <div class="form-grid">
                        <label class="setting"><span class="setting-label">{{ $offsite['has_password'] ? 'New password' : 'Password' }}</span><input class="input" type="password" name="password" minlength="10" maxlength="100" autocomplete="new-password"></label>
                        <label class="setting"><span class="setting-label">Type it again</span><input class="input" type="password" name="password_confirmation" maxlength="100" autocomplete="new-password"></label>
                    </div>
                    @error('password')<span class="field-error">{{ $message }}</span>@enderror
                    @if ($offsite['has_password'])
                        <label class="switch"><input type="checkbox" name="remove_password" value="1"><span class="switch-track"></span> Stop locking (remove the password)</label>
                    @endif
                @else
                    <p class="muted small">This server's PHP cannot make password-locked zip files, so copies are sent as they are. Use a private bucket.</p>
                @endif
            </fieldset>

            <div class="page-actions">
                <button class="btn btn-primary" type="submit"><x-icon name="save" :size="16" /> Save</button>
                <button class="btn btn-soft" type="submit" name="test_now" value="1"><x-icon name="refresh" :size="16" /> Save and test</button>
            </div>
            @if ($offsite['on'] && $offsiteAt)
                <p class="muted small">Last copy: {{ $offsiteName }} · {{ \Illuminate\Support\Carbon::createFromTimestamp($offsiteAt)->diffForHumans() }}</p>
            @endif
        </form>
    </section>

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
                            <small><span class="pill pill-xs">{{ $b['kind'] === 'files' ? 'Files' : 'Database' }}</span> {{ $kb($b['size']) }} · {{ $b['manual'] ? 'made by hand' : 'automatic' }} · {{ $b['name'] }}</small>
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
            <li>Files backup (<code>deepshot-files-….zip</code>): unzip it into <code>laravel/storage/app/private/</code> on the server (cPanel → File Manager → Extract), keeping the folders inside.</li>
            <li>Copies from the cloud storage that end in <code>.zip</code> and were locked: open them with 7-Zip or WinRAR and type your backup password.</li>
        </ol>
    </section>
@endsection
