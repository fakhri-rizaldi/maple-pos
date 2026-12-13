<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('users/index', [
            'users' => User::with('roles')->orderBy('id')->get()->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'username' => $u->username,
                'since' => $u->created_at->format('j M Y'),
                'role' => $u->roles->first()?->name,
                'is_active' => $u->is_active,
                'locked' => $u->locked_at !== null,
                'locked_at' => $u->locked_at?->isToday() ? 'today at '.$u->locked_at->format('H:i') : $u->locked_at?->format('\o\n j M \a\t H:i'),
                'failed_pin_attempts' => $u->failed_pin_attempts,
            ]),
            'roles' => Role::orderByRaw("name = 'Owner' desc")->orderBy('id')->pluck('name'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:50', 'alpha_dash:ascii', Rule::unique('users', 'username')],
            'role' => ['required', Rule::exists('roles', 'name')],
            'pin' => ['required', 'digits:6'],
        ]);

        abort_unless($request->user()->canGrant(Role::findByName($data['role'])), 403);

        $user = User::create(['name' => $data['name'], 'username' => $data['username'], 'pin' => $data['pin']]);
        $user->assignRole($data['role']);
        Audit::log('user.created', $user, ['role' => $data['role']]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'User added']);

        return back();
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:50', 'alpha_dash:ascii', Rule::unique('users', 'username')->ignore($user)],
            'role' => ['required', Rule::exists('roles', 'name')],
            'is_active' => ['required', 'boolean'],
        ]);
        abort_unless($request->user()->canManage($user) && $request->user()->canGrant(Role::findByName($data['role'])), 403);
        abort_if($this->isLastOwner($user) && ($data['role'] !== 'Owner' || ! $data['is_active']), 403, 'Keep at least one active Owner.');

        $user->update(['name' => $data['name'], 'username' => $data['username'], 'is_active' => $data['is_active']]);
        $user->syncRoles($data['role']);
        Audit::log('user.updated', $user, ['role' => $data['role'], 'is_active' => $data['is_active']]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'User saved']);

        return back();
    }

    public function resetPin(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->canManage($user), 403);
        $data = $request->validate(['pin' => ['required', 'digits:6']]);

        $user->update(['pin' => $data['pin']]);
        $user->forceFill(['failed_pin_attempts' => 0, 'locked_at' => null])->save();
        Audit::log('user.pin_reset', $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'PIN reset']);

        return back();
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->canManage($user), 403);
        abort_if($this->isLastOwner($user), 403, 'Keep at least one active Owner.');

        $user->update(['is_active' => false]);
        Audit::log('user.deactivated', $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'User deactivated']);

        return back();
    }

    private function isLastOwner(User $user): bool
    {
        return $user->hasRole('Owner') && User::role('Owner')->where('is_active', true)->whereKeyNot($user->id)->doesntExist();
    }
}
