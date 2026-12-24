@extends('layouts.app')

@section('title', 'Chat · '.$person->name)

@push('scripts')<script src="@asset('assets/js/chat.js')" defer></script>@endpush

@section('content')
    <a class="back-link" href="{{ route('admin.chat.index') }}"><x-icon name="arrow-left" :size="18" /> All chats</a>

    <section class="chat" data-chat data-feed="{{ route('admin.chat.messages', $person) }}" data-send="{{ route('admin.chat.store', $person) }}">
        <div class="chat-head">
            <span class="avatar">{{ $person->initials() }}</span>
            <div class="grow">
                <strong>{{ $person->name }}</strong>
                <small>{{ \App\Support\Phone::display($person->whatsapp) }} · {{ $subscription ? $subscription->planLabel().' plan' : 'Free plan' }}</small>
            </div>
            <a class="btn btn-soft btn-xs" href="{{ route('admin.users.show', $person) }}">Profile</a>
            <a class="btn btn-soft btn-xs" href="https://wa.me/{{ preg_replace('/\D/', '', $person->whatsapp) }}" target="_blank" rel="noopener noreferrer"><x-icon name="whatsapp" :size="14" /> WhatsApp</a>
        </div>

        <div class="chat-feed" data-feed-list aria-live="polite">
            <p class="chat-hint" data-empty @if (count($messages)) hidden @endif>No messages yet.</p>
        </div>

        <form class="chat-compose" data-compose>
            <textarea name="body" rows="1" maxlength="2000" placeholder="Reply to {{ $person->name }}" aria-label="Reply" required></textarea>
            <button class="btn btn-primary chat-send" type="submit" aria-label="Send"><x-icon name="send" :size="18" /></button>
        </form>
        <p class="field-error" data-chat-error hidden></p>
    </section>

    <script type="application/json" id="chat-initial">@json($messages)</script>
@endsection
