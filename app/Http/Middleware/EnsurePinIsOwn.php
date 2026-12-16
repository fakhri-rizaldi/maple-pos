<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A user whose PIN was reset with "choose your own at next sign-in" can reach nothing but the choose-PIN screen and sign-out (see routes/web.php). */
class EnsurePinIsOwn
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->must_change_pin) {
            return $next($request);
        }

        // Fetch/XHR callers (API, broadcasting auth) get a plain refusal; pages and Inertia visits are sent to the screen.
        if ($request->expectsJson() && ! $request->inertia()) {
            abort(403, 'Choose your own PIN first.');
        }

        return redirect('/choose-pin');
    }
}
