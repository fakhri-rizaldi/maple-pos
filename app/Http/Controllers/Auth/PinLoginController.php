<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PinLoginController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    public function create(): Response
    {
        return Inertia::render('auth/login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string'],
            'pin' => ['required', 'digits:6'],
        ]);

        // The row lock keeps parallel guesses from slipping past the attempt limit.
        $user = DB::transaction(function () use ($credentials) {
            $user = User::where('username', $credentials['username'])->lockForUpdate()->first();

            if (! $user) {
                // Same bcrypt cost as a wrong PIN, so response time does not reveal which usernames exist.
                Hash::make($credentials['pin']);

                return null;
            }
            if ($user->locked_at) {
                $this->fail('Account locked. Ask the Owner to reset your PIN.');
            }
            if (! $user->verifyPin($credentials['pin'])) {
                $user->increment('failed_pin_attempts');
                if ($user->failed_pin_attempts >= self::MAX_ATTEMPTS) {
                    $user->forceFill(['locked_at' => now()])->save();
                    Audit::log('auth.locked', $user);
                }

                return null;
            }

            $user->forceFill(['failed_pin_attempts' => 0])->save();

            return $user;
        });

        if (! $user) {
            $this->fail('Incorrect PIN');
        }
        if (! $user->is_active) {
            $this->fail('This account is inactive. Ask the Owner.');
        }

        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        return redirect()->intended('/dashboard');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['pin' => $message]);
    }
}
