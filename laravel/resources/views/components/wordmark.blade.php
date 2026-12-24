{{-- The app name set like the logo: heavy serif capitals, first word blue, the rest slate. --}}
@props(['name' => 'Deep Shot'])
@php
    [$first, $rest] = array_pad(preg_split('/\s+/', trim($name) ?: 'Deep Shot', 2), 2, '');
@endphp
<span {{ $attributes->merge(['class' => 'wordmark']) }}><span class="wordmark-a">{{ $first }}</span>@if ($rest !== '') <span class="wordmark-b">{{ $rest }}</span>@endif</span>
