@extends('layouts.app')

@section('title', 'Chat with us')

@push('scripts')<script src="@asset('assets/js/chat.js')" defer></script>@endpush

@section('content')
    <section class="chat" data-chat data-feed="{{ route('chat.messages') }}" data-send="{{ route('chat.store') }}">
        <div class="chat-head">
            <span class="chat-avatar"><img src="{{ asset('brand/mark.png') }}" alt="" width="28" height="28"></span>
            <div class="grow">
                <strong>{{ $site['brand.name'] ?? 'Deep Shot' }} support</strong>
                <small>We usually reply within a few hours</small>
            </div>
        </div>

        <div class="chat-feed" data-feed-list aria-live="polite">
            <p class="chat-hint" data-empty @if (count($messages)) hidden @endif>Write your question below. Your name and WhatsApp number are shared with our team automatically.</p>
        </div>

        <form class="chat-compose" data-compose>
            <textarea name="body" rows="1" maxlength="1000" placeholder="Type a message" aria-label="Message" required></textarea>
            <button class="btn btn-primary chat-send" type="submit" aria-label="Send"><x-icon name="send" :size="18" /></button>
        </form>
        <p class="field-error" data-chat-error hidden></p>
    </section>

    <script type="application/json" id="chat-initial">@json($messages)</script>
@endsection
