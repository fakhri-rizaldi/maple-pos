<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class HandleAppearance
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Dark only for signed-in staff screens; login, choose-PIN, guest QR pages and the TV stay light.
        $dark = $request->cookie('appearance') === 'dark' && $request->user() && ! $request->routeIs('queue.index', 'guest.*', 'pin.choose*');
        View::share('appearance', $dark ? 'dark' : 'light');

        return $next($request);
    }
}
