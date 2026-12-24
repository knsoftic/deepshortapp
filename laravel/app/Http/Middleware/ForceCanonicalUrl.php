<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On the live site every visit goes to one address: https + the host in APP_URL.
 *
 * Login cookies are https-only and belong to one host, so a page opened on
 * http:// or on www. could never keep a session: every form came back as
 * "Session expired" and the device lock saw each address as a new phone.
 */
class ForceCanonicalUrl
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment('production')) {
            return $next($request);
        }

        $url = parse_url((string) config('app.url'));
        $host = strtolower($url['host'] ?? '');
        $scheme = strtolower($url['scheme'] ?? 'https');

        if ($host === '' || in_array($host, ['localhost', '127.0.0.1'], true)) {
            return $next($request);
        }

        if ($request->getScheme() === $scheme && strtolower($request->getHost()) === $host) {
            return $next($request);
        }

        $port = isset($url['port']) ? ':'.$url['port'] : '';
        $target = $scheme.'://'.$host.$port.$request->getRequestUri();

        // 308 keeps the method and body for forms and gateway calls; pages get a normal 301
        return redirect()->away($target, $request->isMethod('GET') || $request->isMethod('HEAD') ? 301 : 308);
    }
}
