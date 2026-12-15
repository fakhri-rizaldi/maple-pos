<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * back() relies on the Referer header, which some browsers (Safari's tracking protection) trim to the origin,
 * so every action landed on the dashboard. The frontend sends the page URL in X-Return-To; same-origin only.
 */
class UseReturnUrl
{
    public function handle(Request $request, Closure $next): Response
    {
        $to = $request->header('X-Return-To');
        if (is_string($to) && str_starts_with($to, $request->getSchemeAndHttpHost().'/')) {
            $request->headers->set('referer', $to);
        }

        return $next($request);
    }
}
