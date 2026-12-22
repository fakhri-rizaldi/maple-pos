<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Ends the session of a user who was deactivated after signing in. A PIN lock does not: anyone can trigger one by guessing, and it must not end the real user's shift. */
class EnsureUserCanSignIn
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $message = match (true) {
            $user && ! $user->is_active => 'This account is inactive. Ask the Owner.',
            default => null,
        };

        if ($message === null) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login')->withErrors(['pin' => $message]);
    }
}
