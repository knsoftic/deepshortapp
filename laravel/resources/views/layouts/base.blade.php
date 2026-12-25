<!DOCTYPE html>
@php($darkSkin = \App\Support\Settings::themeIsDark($skin ?? null))
<html lang="en" data-skin="{{ $skin ?? 'blue' }}" data-theme="{{ $darkSkin ? 'dark' : 'light' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="{{ $darkSkin ? ($skin === 'gold' ? '#0B0B0C' : '#0D1117') : '#F6F7F9' }}">
    <meta name="color-scheme" content="{{ $darkSkin ? 'dark' : 'light' }}">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', $site['brand.name'] ?? 'Deep Shot') · {{ $site['brand.name'] ?? 'Deep Shot' }}</title>

    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('icons/favicon-32.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('icons/apple-touch-icon.png') }}">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="{{ $site['brand.name'] ?? 'Deep Shot' }}">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">

    <link rel="stylesheet" href="@asset('assets/css/app.css')">
    @stack('head')
    <script src="@asset('assets/js/app.js')" defer></script>
    @stack('scripts')
</head>
<body class="@yield('body-class')">
    @yield('body')
</body>
</html>
