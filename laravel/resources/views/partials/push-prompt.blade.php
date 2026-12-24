{{--
    Asks for notification permission when the app opens, and keeps reminding while it is off:
    not decided yet → every 3 hours; blocked → once a day with steps to allow it in settings;
    iPhone in Safari → once a day with steps to add the app to the Home Screen first.
    The phone's own permission question only appears after a tap (iPhone requires that).
--}}
@php
    try { $pushKey = \App\Services\Push\WebPush::publicKey(); } catch (\Throwable $e) { $pushKey = null; }
@endphp
@if ($pushKey)
    <div class="sheet-backdrop" data-push-sheet hidden
         data-key="{{ $pushKey }}" data-save="{{ route('notifications.subscribe') }}" data-user="{{ auth()->id() }}"
         data-auto="{{ $auto ? '1' : '0' }}">
        <div class="sheet push-sheet" role="dialog" aria-modal="true" aria-labelledby="push-sheet-title">
            <div class="sheet-handle" aria-hidden="true"></div>
            <span class="push-sheet-icon"><x-icon name="bell" :size="28" /></span>
            <h2 id="push-sheet-title" data-push-title>Turn on notifications</h2>
            <p class="muted" data-push-text>Get replies from support, payment updates and special offers straight away, even when the app is closed.</p>
            <ol class="steps" data-push-steps hidden></ol>
            <p class="field-error" data-push-error hidden></p>
            <button type="button" class="btn btn-primary btn-block" data-push-allow>Allow notifications</button>
            <button type="button" class="btn btn-ghost btn-block" data-push-later>Not now</button>
        </div>
    </div>
@endif
