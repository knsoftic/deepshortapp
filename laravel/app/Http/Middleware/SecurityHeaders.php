<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; "
        ."font-src 'self'; connect-src 'self'; manifest-src 'self'; worker-src 'self'; media-src 'self'; "
        ."frame-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'";

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (function_exists('header_remove')) {
            header_remove('X-Powered-By');
        }

        $headers = $response->headers;
        $headers->remove('X-Powered-By');

        // Laravel's debug error page uses inline scripts; keep it readable locally.
        $debugError = config('app.debug') && $response->getStatusCode() >= 500;

        if (! $debugError) {
            // The image importer runs the offline word reader (WebAssembly) in a worker
            $csp = $request->routeIs('admin.templates.from-image')
                ? str_replace("script-src 'self';", "script-src 'self' 'wasm-unsafe-eval';", self::CSP)
                : self::CSP;
            $headers->set('Content-Security-Policy', $csp);
        }

        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->set('Cross-Origin-Resource-Policy', 'same-origin');
        // The microphone is allowed only on the chat screens (voice notes)
        $mic = $request->routeIs('chat', 'admin.chat.show') ? 'microphone=(self)' : 'microphone=()';
        $headers->set('Permissions-Policy', "camera=(), {$mic}, geolocation=(), payment=(), usb=(), interest-cohort=()");

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // Signed-in pages must never be stored by the browser, proxies or the service worker.
        // Private images (thumbnails, own designs) may opt in to the browser's private cache.
        $cacheable = $request->attributes->get('ds_cacheable') === true;
        if (! $cacheable && ($request->user() !== null || $request->hasSession() && $request->session()->has('ds_key'))) {
            $headers->set('Cache-Control', 'no-store, private, max-age=0');
            $headers->set('Pragma', 'no-cache');
        }

        return $response;
    }
}
