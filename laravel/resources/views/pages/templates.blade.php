@extends('layouts.app')

@section('title', 'Templates')

@section('content')
    <div class="chip-row" role="list">
        <span class="chip is-active" role="listitem">All</span>
        @foreach ($categories as $category)
            <span class="chip" role="listitem">{{ $category['label'] }}</span>
        @endforeach
    </div>

    <div class="tpl-grid">
        @foreach ($categories as $category)
            @include('partials.template-card', ['category' => $category])
        @endforeach
    </div>

    <p class="muted-note"><x-icon name="sparkle" :size="16" /> New templates are being added. Designs are rendered on our server, so you always get a clean HD image.</p>
@endsection
