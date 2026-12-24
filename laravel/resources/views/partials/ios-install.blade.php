{{-- iPhone/iPad have no install prompt: show the manual steps instead. --}}
<div class="sheet-backdrop" data-ios-sheet hidden>
    <div class="sheet" role="dialog" aria-modal="true" aria-labelledby="ios-sheet-title">
        <div class="sheet-handle" aria-hidden="true"></div>
        <h2 id="ios-sheet-title">Install Deep Shot</h2>
        <ol class="steps">
            <li>Tap the <strong>Share</strong> button <x-icon name="share" :size="18" /> in Safari.</li>
            <li>Choose <strong>Add to Home Screen</strong>.</li>
            <li>Tap <strong>Add</strong>. Deep Shot opens like an app.</li>
        </ol>
        <button type="button" class="btn btn-primary btn-block" data-ios-sheet-close>Got it</button>
    </div>
</div>
