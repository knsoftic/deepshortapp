@extends('layouts.app')

@section('title', 'Notifications')

@section('content')
    <section class="panel">
        <div class="panel-body">
            <div class="push-box" data-push>
                <span class="start-icon"><x-icon name="bell" :size="22" /></span>
                <div class="grow stack-sm">
                    <strong data-push-state>Checking this phone…</strong>
                    <small class="muted">Replies from support, payment updates, plan reminders and offers.</small>
                </div>
                <button class="btn btn-primary btn-sm" type="button" data-push-on hidden>Turn on</button>
            </div>
        </div>
    </section>

    @if ($notices->isEmpty())
        <div class="empty">
            <span class="empty-icon"><x-icon name="bell" :size="32" /></span>
            <h3>No notifications yet</h3>
            <p>Offers, replies and updates will show up here.</p>
        </div>
    @else
        <section class="panel">
            <ul class="list notice-list">
                @foreach ($notices as $notice)
                    <li class="{{ $notice->id > $seen ? 'is-new' : '' }}">
                        <span class="notice-icon kind-{{ $notice->kind }}"><x-icon :name="$notice->icon()" :size="20" /></span>
                        <a class="grow" href="{{ $notice->url }}">
                            <strong>{{ $notice->title }}</strong>
                            <small>{{ $notice->body }}</small>
                        </a>
                        <small class="muted">{{ $notice->created_at?->diffForHumans(short: true) }}</small>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection
