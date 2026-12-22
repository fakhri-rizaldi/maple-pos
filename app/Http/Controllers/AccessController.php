<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\Audit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class AccessController extends Controller
{
    /** The app's own roles: seeding and the notification defaults name them. */
    private const BUILT_IN = ['Owner', 'Kasir', 'Dapur'];

    public function index(): Response
    {
        return Inertia::render('access/index', [
            'groups' => collect(PermissionSeeder::PERMISSIONS)->map(fn ($perms) => collect($perms)
                ->map(fn ($p, $key) => ['key' => $key, 'label' => $p[0], 'description' => $p[1]])->values())->all(),
            'roles' => Role::with('permissions')->withCount('users')->orderByRaw("name = 'Owner' desc")->orderBy('id')->get()
                ->map(fn (Role $r) => ['id' => $r->id, 'built_in' => in_array($r->name, self::BUILT_IN, true), 'name' => $r->name, 'description' => $r->description, 'users' => $r->users_count, 'permissions' => $r->permissions->pluck('name')->all()]),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_if(array_key_exists('Owner', $request->input('roles', [])), 403, 'The Owner role cannot be changed.');

        $data = $request->validate([
            'roles' => ['present', 'array'],
            'roles.*' => ['array'],
            'roles.*.*' => ['string', Rule::exists('permissions', 'name')],
        ]);

        $actor = $request->user();
        $held = $actor->getAllPermissions()->pluck('name');

        // Read and write under the roles' row locks: a check made on stale permissions must not undo someone else's save.
        DB::transaction(function () use ($data, $actor, $held) {
            $roles = Role::whereIn('name', array_keys($data['roles']))->lockForUpdate()->get()->load('permissions')->keyBy('name');
            $changes = [];

            foreach ($data['roles'] as $name => $keys) {
                $role = $roles[$name] ?? throw ValidationException::withMessages(["roles.$name" => 'Unknown role.']);
                $before = $role->permissions->pluck('name');
                $added = collect($keys)->diff($before)->values();
                $removed = $before->diff($keys)->values();
                // Non-Owners cannot edit their own role, a role that outranks them, or move keys they do not hold.
                abort_unless($actor->isOwner() || (! $actor->hasRole($name) && $actor->canGrant($role) && $added->merge($removed)->diff($held)->isEmpty()), 403);
                $changes[] = [$role, $keys, $added, $removed];
            }

            foreach ($changes as [$role, $keys, $added, $removed]) {
                $role->syncPermissions($keys);
                if ($added->merge($removed)->isNotEmpty()) {
                    Audit::log('access.changed', $role, ['role' => $role->name, 'added' => $added->all(), 'removed' => $removed->all()]);
                }
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Access saved']);

        return back();
    }

    public function storeRole(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40', Rule::unique('roles', 'name')],
            'description' => ['nullable', 'string', 'max:120'],
            'copy_from' => ['nullable', Rule::exists('roles', 'name')],
        ]);

        $source = ($data['copy_from'] ?? null) ? Role::findByName($data['copy_from']) : null;
        abort_if($source && ! $request->user()->canGrant($source), 403);

        $role = Role::create(['name' => $data['name']]);
        $role->forceFill(['description' => ($data['description'] ?? null) ?: null])->save();
        $source && $role->syncPermissions($source->permissions);
        Audit::log('access.changed', $role, ['role' => $role->name, 'created' => true, 'copy_from' => $data['copy_from'] ?? null]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Role added']);

        return back();
    }

    public function destroyRole(Request $request, Role $role): RedirectResponse
    {
        abort_if(in_array($role->name, self::BUILT_IN, true), 403, "The {$role->name} role cannot be deleted.");
        abort_unless($request->user()->isOwner() || (! $request->user()->hasRole($role) && $request->user()->canGrant($role)), 403);

        DB::transaction(function () use ($role) {
            Role::lockForUpdate()->findOrFail($role->id);
            // Their only role: without it they could sign in but open nothing.
            if ($n = $role->users()->count()) {
                throw ValidationException::withMessages(['role' => $n === 1 ? '1 user still has this role. Give them another role first.' : "{$n} users still have this role. Give them another role first."]);
            }
            // A ticked name left behind would make the notification settings refuse to save.
            if ($matrix = Setting::get('notify_matrix')) {
                Setting::put('notify_matrix', array_map(fn ($names) => array_values(array_diff($names, [$role->name])), $matrix));
            }
            Audit::log('access.changed', $role, ['role' => $role->name, 'deleted' => true, 'removed' => $role->permissions->pluck('name')->all()]);
            $role->delete();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => "Role {$role->name} deleted"]);

        return back();
    }
}
