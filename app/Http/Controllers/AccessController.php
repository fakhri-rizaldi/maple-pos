<?php

namespace App\Http\Controllers;

use App\Services\Audit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class AccessController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('access/index', [
            'groups' => collect(PermissionSeeder::PERMISSIONS)->map(fn ($perms) => collect($perms)
                ->map(fn ($p, $key) => ['key' => $key, 'label' => $p[0], 'description' => $p[1]])->values())->all(),
            'roles' => Role::with('permissions')->withCount('users')->orderByRaw("name = 'Owner' desc")->orderBy('id')->get()
                ->map(fn (Role $r) => ['name' => $r->name, 'description' => $r->description, 'users' => $r->users_count, 'permissions' => $r->permissions->pluck('name')->all()]),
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

        $roles = Role::with('permissions')->whereIn('name', array_keys($data['roles']))->get()->keyBy('name');
        $actor = $request->user();
        $held = $actor->getAllPermissions()->pluck('name');
        $changes = [];

        foreach ($data['roles'] as $name => $keys) {
            $role = $roles[$name] ?? throw ValidationException::withMessages(["roles.$name" => 'Unknown role.']);
            $before = $role->permissions->pluck('name');
            $added = collect($keys)->diff($before)->values();
            $removed = $before->diff($keys)->values();
            // Non-Owners cannot edit their own role or move keys they do not hold.
            abort_unless($actor->isOwner() || (! $actor->hasRole($name) && $added->merge($removed)->diff($held)->isEmpty()), 403);
            $changes[] = [$role, $keys, $added, $removed];
        }

        foreach ($changes as [$role, $keys, $added, $removed]) {
            $role->syncPermissions($keys);
            if ($added->merge($removed)->isNotEmpty()) {
                Audit::log('access.changed', $role, ['role' => $role->name, 'added' => $added->all(), 'removed' => $removed->all()]);
            }
        }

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
}
