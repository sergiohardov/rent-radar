<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The hosting can do it for the main domain only, and the app is on a subdomain. Without this the login
 * page opens by http too: the email goes there in the open, and nobody can log in, as the session cookie
 * is for https.
 */
final class RedirectToHttps
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return app()->isProduction() && ! $request->isSecure()
            ? redirect()->secure($request->getRequestUri(), 301)
            : $next($request);
    }
}
