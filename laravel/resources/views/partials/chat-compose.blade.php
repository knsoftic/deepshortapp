{{--
    Chat composer: text, one picture (with an optional caption) or a voice note.
    Only pictures can be picked; documents and other files are not offered or accepted.
--}}
<div class="chat-attach" data-attach-preview hidden>
    <img alt="" data-attach-img>
    <span class="grow">Picture ready. Add a caption or tap send.</span>
    <button type="button" class="icon-btn" data-attach-clear aria-label="Remove picture"><x-icon name="x" :size="18" /></button>
</div>

<form class="chat-compose" data-compose>
    <label class="chat-tool" title="Send a picture">
        <x-icon name="image" :size="22" />
        <span class="sr-only">Send a picture</span>
        <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" data-image-pick hidden>
    </label>
    <textarea name="body" rows="1" maxlength="{{ $max }}" placeholder="{{ $placeholder }}" aria-label="Message"></textarea>
    <button class="btn btn-primary chat-send" type="submit" aria-label="Send" data-send-button hidden><x-icon name="send" :size="18" /></button>
    <button class="btn btn-primary chat-send" type="button" aria-label="Record a voice note" title="Record a voice note" data-mic><x-icon name="mic" :size="20" /></button>
</form>

<div class="chat-recorder" data-recorder hidden>
    <button type="button" class="icon-btn" data-rec-cancel aria-label="Cancel voice note"><x-icon name="trash" :size="20" /></button>
    <span class="rec-dot" aria-hidden="true"></span>
    <strong data-rec-time>0:00</strong>
    <span class="grow muted">Recording · up to 2 min</span>
    <button type="button" class="btn btn-primary chat-send" data-rec-send aria-label="Send voice note"><x-icon name="send" :size="18" /></button>
</div>

<p class="field-error" data-chat-error hidden></p>

<dialog class="chat-viewer" data-viewer aria-label="Picture">
    <img alt="Picture from the chat" data-viewer-img>
    <button type="button" class="icon-btn chat-viewer-close" data-viewer-close aria-label="Close"><x-icon name="x" :size="22" /></button>
</dialog>

<template data-chat-icons>
    <span data-i="play"><x-icon name="play" :size="18" /></span>
    <span data-i="pause"><x-icon name="pause" :size="18" /></span>
</template>
