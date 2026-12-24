{{--
    Floating help button for signed-in users. Opens WhatsApp or Telegram with a message that
    already says who is writing (name, WhatsApp number, plan); the user only presses Send.
    Works without JavaScript (<details>), so it fits the strict CSP.
--}}
@props(['chat' => false])
@php
    $user = auth()->user();
    $wa = preg_replace('/\D/', '', \App\Support\Settings::get('contact.whatsapp'));
    $tg = ltrim(trim(\App\Support\Settings::get('contact.telegram')), '@');
    $tg = preg_match('/^[A-Za-z0-9_]{4,32}$/', $tg) ? $tg : '';
    $unread = $chat && $user ? \App\Models\ChatMessage::where('user_id', $user->id)->where('from_admin', true)->whereNull('read_at')->count() : 0;

    $text = strtr(\App\Support\Settings::get('contact.message'), [
        '{name}' => $user?->name ?? '',
        '{whatsapp}' => $user ? \App\Support\Phone::display($user->whatsapp) : '',
        '{plan}' => $user?->activeSubscription()?->planLabel() ?? 'Free',
        '{id}' => (string) ($user?->id ?? ''),
    ]);
@endphp

@if ($user && ($wa !== '' || $tg !== '' || $chat))
    <details class="contact-fab">
        <summary aria-label="Contact us">
            <x-icon name="chat" :size="24" class="when-closed" />
            <x-icon name="x" :size="22" class="when-open" />
            @if ($unread)<span class="contact-dot">{{ $unread }}</span>@endif
        </summary>
        <div class="contact-sheet" role="menu">
            <p class="contact-title">Need help? Message us</p>
            @if ($wa !== '')
                <a role="menuitem" class="contact-option" href="https://wa.me/{{ $wa }}?text={{ rawurlencode($text) }}" target="_blank" rel="noopener noreferrer">
                    <span class="contact-mark is-whatsapp"><x-icon name="whatsapp" :size="20" /></span>
                    <span class="grow"><strong>WhatsApp</strong><small>Your name and number are already written</small></span>
                </a>
            @endif
            @if ($tg !== '')
                <a role="menuitem" class="contact-option" href="https://t.me/{{ $tg }}?text={{ rawurlencode($text) }}" target="_blank" rel="noopener noreferrer">
                    <span class="contact-mark is-telegram"><x-icon name="telegram" :size="20" /></span>
                    <span class="grow"><strong>Telegram</strong><small>{{ '@'.$tg }}</small></span>
                </a>
            @endif
            @if ($chat)
                <a role="menuitem" class="contact-option" href="{{ route('chat') }}">
                    <span class="contact-mark is-chat"><x-icon name="chat" :size="20" /></span>
                    <span class="grow"><strong>Chat here</strong><small>{{ $unread ? $unread.' new '.Str::plural('reply', $unread) : 'Message us inside the app' }}</small></span>
                </a>
            @endif
        </div>
    </details>
@endif
