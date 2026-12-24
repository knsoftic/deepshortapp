@extends('layouts.app')

@section('title', 'My Designs')

@section('content')
    <div class="empty">
        <span class="empty-icon"><x-icon name="image" :size="34" /></span>
        <h2>No designs yet</h2>
        <p>Images you create will appear here, ready to download again.</p>
        <a class="btn btn-primary" href="{{ route('templates') }}"><x-icon name="plus" :size="18" /> Create your first design</a>
    </div>
@endsection
