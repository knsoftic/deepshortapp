<?php

use App\Http\Middleware\AssignDeviceToken;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureDeviceSession;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            AssignDeviceToken::class,
            SecurityHeaders::class,
        ]);

        // The payment gateway posts here from its own servers; it is checked by IP and signature instead.
        $middleware->validateCsrfTokens(except: ['payments/haoxpay/notify']);

        $middleware->alias([
            'device.session' => EnsureDeviceSession::class,
            'admin' => EnsureAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();

// The web root sits next to this folder: Deep Short/public locally,
// public_html on cPanel hosting (laravel/ stays outside the web root).
$root = dirname(__DIR__, 2);
$app->usePublicPath(is_dir($root.'/public_html') && ! is_dir($root.'/public') ? $root.'/public_html' : $root.'/public');

return $app;
