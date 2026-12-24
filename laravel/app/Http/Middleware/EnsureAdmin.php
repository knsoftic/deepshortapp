<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Admin area. Non-admins get a plain 404 so the panel's existence is not revealed. */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isAdmin() && $request->user()->isActive(), 404);

        return $next($request);
    }
}
