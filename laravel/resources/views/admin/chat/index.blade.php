@extends('layouts.app')

@section('title', 'Chat')

@section('content')
    <div class="page-head">
        <div>
            <h2>Chat</h2>
            <p>Messages users send from the help button. Turn on <a href="{{ route('admin.notifications') }}">phone notifications</a> to hear about them right away.</p>
        </div>
    </div>

    @if ($threads->isEmpty())
        <div class="empty">
            <span class="empty-icon"><x-icon name="chat" :size="32" /></span>
            <h3>No messages yet</h3>
        </div>
    @else
        <section class="panel">
            <ul class="list">
                @foreach ($threads as $thread)
                    @php $person = $users[$thread->user_id] ?? null; $msg = $last[$thread->last_id] ?? null; @endphp
                    @continue(! $person)
                    <li>
                        <span class="avatar">{{ $person->initials() }}</span>
                        <a class="grow" href="{{ route('admin.chat.show', $person) }}">
                            <strong>{{ $person->name }} <small class="muted">{{ \App\Support\Phone::display($person->whatsapp) }}</small></strong>
                            <small>{{ $msg?->from_admin ? 'You: ' : '' }}{{ Str::limit($msg?->preview(), 90) }}</small>
                        </a>
                        <small class="muted">{{ $msg?->created_at->diffForHumans(short: true) }}</small>
                        @if ($thread->unread > 0)<span class="count-badge">{{ $thread->unread }}</span>@endif
                    </li>
                @endforeach
            </ul>
        </section>
        {{ $threads->links() }}
    @endif

    <section class="panel">
        <div class="panel-head"><h3><x-icon name="trash" :size="18" /> Clear old chats</h3></div>
        <div class="panel-body stack">
            <p class="muted">{{ number_format($total) }} {{ Str::plural('message', $total) }} stored.
                Automatic clearing: <strong>{{ $keep > 0 ? 'messages older than '.($keep === 7 ? '1 week' : ($keep === 30 ? '1 month' : '3 months')) : 'off' }}</strong>
                (<a href="{{ route('admin.settings.index') }}">change in Site settings</a>).</p>
            <form class="chat-clear" method="POST" action="{{ route('admin.chat.clear') }}" data-confirm="Delete these messages with their pictures and voice notes? This cannot be undone.">
                @csrf
                <select class="select" name="older" aria-label="Which messages">
                    <option value="90">Older than 3 months</option>
                    <option value="30">Older than 1 month</option>
                    <option value="7">Older than 1 week</option>
                    <option value="all">All chats</option>
                </select>
                <button class="btn btn-danger btn-sm" type="submit"><x-icon name="trash" :size="16" /> Delete now</button>
            </form>
        </div>
    </section>
@endsection
