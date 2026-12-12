<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Ends the session of a user who was locked or deactivated after signing in. */
class EnsureUserCanSignIn
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $message = match (true) {
            $user?->locked_at !== null => 'Account locked. Ask the Owner to reset your PIN.',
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
