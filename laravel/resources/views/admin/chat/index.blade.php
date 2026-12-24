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
                            <small>{{ $msg?->from_admin ? 'You: ' : '' }}{{ Str::limit($msg?->body, 90) }}</small>
                        </a>
                        <small class="muted">{{ $msg?->created_at->diffForHumans(short: true) }}</small>
                        @if ($thread->unread > 0)<span class="count-badge">{{ $thread->unread }}</span>@endif
                    </li>
                @endforeach
            </ul>
        </section>
        {{ $threads->links() }}
    @endif
@endsection
