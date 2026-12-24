<?php

use App\Http\Middleware\AssignDeviceToken;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureDeviceSession;
use App\Http\Middleware\ForceCanonicalUrl;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Live site: http:// and www. go to the one https address the login cookies work on.
        $middleware->prepend(ForceCanonicalUrl::class);

        $middleware->web(append: [
            AssignDeviceToken::class,
            SecurityHeaders::class,
        ]);

        // The payment gateway posts here from its own servers; it is checked by IP and signature instead.
        $middleware->validateCsrfTokens(except: ['payments/haoxpay/notify', 'push/pending']);

        $middleware->alias([
            'device.session' => EnsureDeviceSession::class,
            'admin' => EnsureAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // A form that was open too long: show it again with a fresh token instead of a dead end.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($e->getStatusCode() !== 419 || $request->expectsJson() || ! $request->hasSession()) {
                return null;
            }
            $back = url()->previous();
            if (! str_starts_with($back, url('/'))) {
                $back = url('/');
            }

            return redirect()->to($back)
                ->withInput($request->except(['password', 'password_confirmation', 'current_password', '_token']))
                ->with('warning', 'The page was open for a long time, so it was refreshed. Please try again.');
        });
    })->create();

// The web root sits next to this folder: Deep Short/public locally,
// public_html on cPanel hosting (laravel/ stays outside the web root).
$root = dirname(__DIR__, 2);
$app->usePublicPath(is_dir($root.'/public_html') && ! is_dir($root.'/public') ? $root.'/public_html' : $root.'/public');

return $app;
