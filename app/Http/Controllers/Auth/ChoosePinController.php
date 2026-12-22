<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The screen a user lands on after signing in with a temporary PIN. */
class ChoosePinController extends Controller
{
    public function create(Request $request): Response|RedirectResponse
    {
        return $request->user()->must_change_pin ? Inertia::render('auth/choose-pin') : redirect('/dashboard');
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->must_change_pin, 403);
        $data = $request->validate(['current_pin' => ['required', 'digits:6'], 'pin' => ['required', 'digits:6', 'confirmed']]);
        // A signed-in screen left open is not proof of who stands at it: the temporary PIN is.
        $user->verifyPin($data['current_pin']) || throw ValidationException::withMessages(['current_pin' => 'The temporary PIN is incorrect.']);

        if ($user->verifyPin($data['pin'])) {
            throw ValidationException::withMessages(['pin' => 'Choose a PIN different from the temporary one.']);
        }

        $user->forceFill(['pin' => $data['pin'], 'must_change_pin' => false])->save();
        DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
        Audit::log('user.pin_chosen', $user);

        return redirect('/dashboard');
    }
}
