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
            <p class="chat-hint" data-empty @if (count($messages)) hidden @endif>Write your question, send a picture or record a voice note. Your name and WhatsApp number are shared with our team automatically.</p>
        </div>

        @include('partials.chat-compose', ['max' => 1000, 'placeholder' => 'Type a message'])
    </section>

    <script type="application/json" id="chat-initial">@json($messages)</script>
@endsection
