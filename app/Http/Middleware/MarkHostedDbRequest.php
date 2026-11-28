<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Marks app-database calls (/{category}/{year}/{slug}/_db/...) as XHR before
 * the session starts, so the session doesn't record them as the "previous
 * page" that RENTAK's back() redirects would return to, and unexpected
 * errors render as JSON for the app instead of an HTML page.
 *
 * Every answer is stamped X-Rentak-Db: 1, so a block page from a firewall
 * in front of RENTAK (Cloudflare, SafeLine) can be told apart from RENTAK's
 * own errors (see the Database page's firewall check).
 */
class MarkHostedDbRequest
{
    public function handle(Request $request, Closure $next)
    {
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        $response = $next($request);
        $response->headers->set('X-Rentak-Db', '1');

        return $response;
    }
}
