@extends('layouts.base')

@section('title', 'Edit · '.$template->name)
@section('body-class', 'editor-body')

@push('head')<link rel="stylesheet" href="@asset('assets/css/editor.css')">@endpush
@push('scripts')<script src="@asset('assets/js/editor.js')" defer></script>@endpush

@section('body')
<div class="ed" data-editor>
    {{-- Top bar --}}
    <header class="ed-top">
        <a class="ed-icon-btn" href="{{ route('admin.templates.index') }}" title="Back to templates" data-leave><x-icon name="arrow-left" :size="20" /></a>
        <div class="ed-title">
            <input class="ed-name" data-name maxlength="120" aria-label="Template name">
            <span class="ed-status" data-status></span>
        </div>

        <label class="ed-family" title="Main template and its variants">
            <x-icon name="layers" :size="16" />
            <select data-family aria-label="Switch variant"></select>
        </label>
        <button class="ed-btn" type="button" data-new-variant title="Copy this design as a new variant"><x-icon name="plus" :size="16" /> <span>Variant</span></button>
        <a class="ed-icon-btn" data-details data-leave title="Details: name, category, plans, manage variants"><x-icon name="settings" :size="18" /></a>
        @if ($template->parent_id)
            <button class="ed-icon-btn ed-danger" type="button" data-delete-variant title="Delete this variant" aria-label="Delete this variant"><x-icon name="trash" :size="18" /></button>
        @endif

        <span class="ed-spacer"></span>

        <button class="ed-icon-btn" type="button" data-ui-toggle title="Light / dark workspace" aria-label="Switch light or dark workspace">
            <x-icon name="sun" :size="17" class="ui-when-dark" /><x-icon name="moon" :size="17" class="ui-when-light" />
        </button>
        <span class="ed-divider"></span>

        <div class="ed-group">
            <button class="ed-icon-btn" type="button" data-undo title="Undo (Ctrl+Z)"><x-icon name="undo" :size="18" /></button>
            <button class="ed-icon-btn" type="button" data-redo title="Redo (Ctrl+Y)"><x-icon name="redo" :size="18" /></button>
        </div>
        <div class="ed-group ed-zoom">
            <button class="ed-icon-btn" type="button" data-zoom="out" title="Zoom out (-)"><x-icon name="zoom-out" :size="18" /></button>
            <button class="ed-zoom-label" type="button" data-zoom="fit" title="Fit to screen (0)">100%</button>
            <button class="ed-icon-btn" type="button" data-zoom="in" title="Zoom in (+)"><x-icon name="zoom-in" :size="18" /></button>
        </div>
        <button class="ed-icon-btn" type="button" data-history title="Version history — go back to an earlier save"><x-icon name="clock" :size="18" /></button>
        <a class="ed-icon-btn" data-export title="Export this template with its variants (.zip)"><x-icon name="download" :size="18" /></a>
        <button class="ed-icon-btn" type="button" data-help title="Keyboard shortcuts">?</button>
        <span class="ed-divider"></span>
        <a class="ed-btn" data-user-view target="_blank" rel="noopener" title="Open as a user"><x-icon name="external" :size="16" /> <span>Try it</span></a>
        <button class="ed-btn" type="button" data-publish></button>
        <button class="ed-btn ed-btn-primary" type="button" data-save title="Save (Ctrl+S)"><x-icon name="save" :size="16" /> <span data-save-label>Save</span></button>
    </header>

    {{-- Left: add elements / layers --}}
    <aside class="ed-left" data-panel="left">
        <nav class="ed-tabs" role="tablist">
            <button type="button" class="is-active" data-tab="add" role="tab"><x-icon name="plus" :size="16" /> Add</button>
            <button type="button" data-tab="inputs" role="tab" title="What users fill in"><x-icon name="edit" :size="16" /> Inputs</button>
            <button type="button" data-tab="layers" role="tab"><x-icon name="layers" :size="16" /> Layers</button>
        </nav>
        <div class="ed-scroll" data-tab-panel="add"></div>
        <div class="ed-scroll" data-tab-panel="inputs" hidden></div>
        <div class="ed-scroll" data-tab-panel="layers" hidden>
            <ul class="ed-layers" data-layers></ul>
        </div>
    </aside>

    {{-- Canvas --}}
    <main class="ed-wrap" data-wrap>
        <div class="ed-stage" data-stage>
            <img class="ed-render" data-render alt="" draggable="false">
            <div class="ed-overlay" data-overlay></div>
            <div class="ed-guides" data-guides></div>
        </div>
        <div class="ed-statusbar">
            <span data-cursor>—</span>
            <span data-canvas-size></span>
            <span class="ed-render-state" data-render-state>Ready</span>
        </div>
    </main>

    {{-- Right: properties --}}
    <aside class="ed-right" data-panel="right">
        <div class="ed-scroll" data-props></div>
    </aside>

    {{-- Phone / tablet: panel switcher --}}
    <nav class="ed-mobile-nav">
        <button type="button" data-mobile="left"><x-icon name="plus" :size="20" /> Add</button>
        <button type="button" data-mobile="canvas" class="is-active"><x-icon name="image" :size="20" /> Canvas</button>
        <button type="button" data-mobile="right"><x-icon name="settings" :size="20" /> Edit</button>
    </nav>
</div>

{{-- Asset picker --}}
<dialog class="ed-dialog" data-picker>
    <form method="dialog" class="ed-dialog-head">
        <strong data-picker-title>Choose</strong>
        <button class="ed-icon-btn" value="cancel" aria-label="Close"><x-icon name="x" :size="18" /></button>
    </form>
    <nav class="ed-tabs" data-picker-tabs></nav>
    <div class="ed-picker-tools">
        <input class="input" type="search" placeholder="Search" data-picker-search aria-label="Search">
        <label class="ed-btn ed-btn-primary ed-upload">
            <x-icon name="upload" :size="16" /> Upload
            <input type="file" multiple data-picker-upload>
        </label>
    </div>
    <div class="ed-picker-grid" data-picker-grid></div>
</dialog>

{{-- Version history --}}
<dialog class="ed-dialog" data-history-dialog>
    <form method="dialog" class="ed-dialog-head">
        <strong>Version history</strong>
        <button class="ed-icon-btn" value="cancel" aria-label="Close"><x-icon name="x" :size="18" /></button>
    </form>
    <p class="ed-dialog-note">Every save is kept (last 60). Restoring loads that version into the editor — press Save to keep it, or Undo to go back.</p>
    <div class="ed-history" data-history-list></div>
</dialog>

{{-- Shortcuts --}}
<dialog class="ed-dialog ed-help" data-help-dialog>
    <form method="dialog" class="ed-dialog-head">
        <strong>Keyboard shortcuts</strong>
        <button class="ed-icon-btn" value="cancel" aria-label="Close"><x-icon name="x" :size="18" /></button>
    </form>
    <dl class="ed-keys">
        <dt>Arrow keys</dt><dd>Move 1 px (Shift = 10 px)</dd>
        <dt>Drag a corner</dt><dd>Resize (Shift keeps the shape)</dd>
        <dt>Alt while dragging</dt><dd>Turn off snapping</dd>
        <dt>Shift + click</dt><dd>Select several layers</dd>
        <dt>Ctrl + G / Ctrl + Shift + G</dt><dd>Group / ungroup the selected layers</dd>
        <dt>Ctrl + click</dt><dd>Pick one layer inside a group</dd>
        <dt>Ctrl + Z / Ctrl + Y</dt><dd>Undo / redo</dd>
        <dt>Ctrl + C / V / D</dt><dd>Copy, paste, duplicate (paste also works in other templates)</dd>
        <dt>Ctrl + ] / [</dt><dd>Bring forward / send backward (z-index)</dd>
        <dt>Ctrl + Shift + ] / [</dt><dd>Bring to front / send to back</dd>
        <dt>Delete</dt><dd>Delete selected layers</dd>
        <dt>Ctrl + A</dt><dd>Select all</dd>
        <dt>Ctrl + S</dt><dd>Save</dd>
        <dt>+ / - / 0 / 1</dt><dd>Zoom in, out, fit, 100%</dd>
        <dt>Double-click text</dt><dd>Edit the text</dd>
        <dt>@{{name}} in a text</dt><dd>Replaced by what the user types in the input 
        <dt>Drop or paste an image</dt><dd>Uploads it and adds it to the design</dd>
    </dl>
</dialog>

<div class="ed-toast" data-toast role="status" hidden></div>
<div class="ed-context" data-context hidden></div>

<script type="application/json" id="editor-config">@json($config)</script>
@endsection
