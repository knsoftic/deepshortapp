@extends('layouts.base')

@section('body-class', 'auth-body')

@section('body')
    <main class="auth">
        <div class="auth-card error-card">
            <p class="error-code">@yield('code')</p>
            <h1 class="auth-title">@yield('message')</h1>
            <p class="auth-sub">@yield('hint')</p>
            <a class="btn btn-primary btn-block" href="{{ url('/') }}">Go to Deep Shot</a>
        </div>
    </main>
@endsection
