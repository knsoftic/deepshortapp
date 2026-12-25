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
            @include('partials.phone-alert-help')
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
                    @if ($notice->kind === 'promo' && ($notice->details || $notice->image || $notice->button))
                        <li class="notice-rich style-{{ $notice->style }} {{ $notice->id > $seen ? 'is-new' : '' }}">
                            <span class="notice-icon"><x-icon :name="$notice->icon()" :size="20" /></span>
                            <div class="grow stack-sm">
                                <span class="np-chip">{{ $notice->styleLabel() }}</span>
                                <strong>{{ $notice->title }}</strong>
                                <p class="notice-details">{{ $notice->details ?: $notice->body }}</p>
                                @if ($notice->image)<img class="notice-image" src="{{ $notice->imageUrl() }}" alt="" loading="lazy">@endif
                                <div class="notice-foot">
                                    <a class="btn btn-primary btn-sm" href="{{ $notice->url }}">{{ $notice->button ?: 'Open' }}</a>
                                    <small class="muted">{{ $notice->created_at?->diffForHumans(short: true) }}@if ($notice->expires_at) · until {{ $notice->expires_at->format('d M') }}@endif</small>
                                </div>
                            </div>
                        </li>
                    @else
                        <li class="{{ $notice->id > $seen ? 'is-new' : '' }}">
                            <span class="notice-icon kind-{{ $notice->kind }} style-{{ $notice->style }}"><x-icon :name="$notice->icon()" :size="20" /></span>
                            <a class="grow" href="{{ $notice->url }}">
                                <strong>{{ $notice->title }}</strong>
                                <small>{{ $notice->body }}</small>
                            </a>
                            <small class="muted">{{ $notice->created_at?->diffForHumans(short: true) }}</small>
                        </li>
                    @endif
                @endforeach
            </ul>
        </section>
    @endif
@endsection
