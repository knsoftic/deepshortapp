{{-- An admin's notification marked "show as a popup": once per person, until they close it --}}
<dialog class="notice-popup style-{{ $notice->style }}" data-notice-popup aria-labelledby="notice-popup-title">
    <form method="POST" action="{{ route('notifications.dismiss', $notice) }}" class="notice-popup-body" data-notice-dismiss>
        @csrf
        @if ($notice->image)<img class="notice-popup-image" src="{{ $notice->imageUrl() }}" alt="">@endif
        <div class="notice-popup-text">
            <span class="np-chip"><x-icon :name="$notice->icon()" :size="14" /> {{ $notice->styleLabel() }}</span>
            <h3 id="notice-popup-title">{{ $notice->title }}</h3>
            <p class="notice-details">{{ $notice->details ?: $notice->body }}</p>
        </div>
        <div class="notice-popup-actions">
            <button class="btn btn-primary btn-block" type="submit" name="go" value="open">{{ $notice->button ?: 'Open' }}</button>
            <button class="btn btn-ghost btn-block" type="submit" name="go" value="close">Close</button>
        </div>
    </form>
</dialog>