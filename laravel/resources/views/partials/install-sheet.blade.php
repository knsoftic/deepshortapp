{{--
    "Install app" popup.
    Android and computers (Chrome, Edge, Samsung Internet): one tap on Install opens the browser's own install box.
    iPhone/iPad have no install box, so the short steps are shown (Share → Add to Home Screen).
    In-app browsers (Facebook, Instagram…) cannot install, so they are asked to open the page in the browser first.
    It opens by itself at most once a day until the app is installed; "Install app" buttons open it any time.
--}}
@php $installName = $site['brand.name'] ?? 'Deep Shot'; @endphp
<div class="sheet-backdrop" data-install-sheet hidden data-auto="{{ ($auto ?? true) ? '1' : '0' }}">
    <div class="sheet install-sheet" role="dialog" aria-modal="true" aria-labelledby="install-sheet-title">
        <div class="sheet-handle" aria-hidden="true"></div>
        <img class="install-sheet-icon" src="{{ asset('icons/icon-192.png') }}" alt="" width="64" height="64">
        <h2 id="install-sheet-title">Install {{ $installName }}</h2>
        <p class="muted">Opens full screen like a real app, straight from your Home Screen. No app store, takes a second.</p>

        <ol class="steps" data-install-steps="ios" hidden>
            <li>Tap <strong>Share</strong> <x-icon name="share" :size="18" /> in Safari's bar. On newer iPhones tap <strong>⋯</strong> <x-icon name="more-h" :size="18" /> first, then Share.</li>
            <li>Tap <strong>Add to Home Screen</strong> <x-icon name="plus-square" :size="18" /> (scroll down a little if you don't see it).</li>
            <li>Tap <strong>Add</strong>. Open {{ $installName }} from your Home Screen.</li>
        </ol>
        <ol class="steps" data-install-steps="android" hidden>
            <li>If you see <strong>Open in Chrome</strong> in the menu, tap it first.</li>
            <li>Tap the browser menu <strong>⋮</strong> <x-icon name="more" :size="18" />.</li>
            <li>Tap <strong>Install app</strong> or <strong>Add to Home screen</strong>, then <strong>Install</strong>.</li>
        </ol>
        <ol class="steps" data-install-steps="inapp" hidden>
            <li>This page is open inside another app, which cannot install apps.</li>
            <li>Tap the menu <strong>⋮</strong> or <strong>⋯</strong> at the top and choose <strong>Open in browser</strong> (Chrome or Safari).</li>
            <li>There, tap <strong>Install</strong>.</li>
        </ol>

        <button type="button" class="btn btn-primary btn-block" data-install-go hidden><x-icon name="download" :size="18" /> Install</button>
        <button type="button" class="btn btn-ghost btn-block" data-install-later>Not now</button>
    </div>
</div>
