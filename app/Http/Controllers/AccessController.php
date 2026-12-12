<?php

namespace App\Http\Controllers;

use App\Services\Audit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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
            'roles' => Role::with('permissions')->withCount('users')->orderByRaw("name = 'Owner' desc")->orderBy('name')->get()
                ->map(fn (Role $r) => ['name' => $r->name, 'users' => $r->users_count, 'permissions' => $r->permissions->pluck('name')->all()]),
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

        foreach ($data['roles'] as $name => $keys) {
            $role = Role::findByName($name);
            $before = $role->permissions->pluck('name');
            $role->syncPermissions($keys);

            if ($before->diff($keys)->isNotEmpty() || collect($keys)->diff($before)->isNotEmpty()) {
                Audit::log('access.changed', $role, [
                    'role' => $name,
                    'added' => array_values(collect($keys)->diff($before)->all()),
                    'removed' => array_values($before->diff($keys)->all()),
                ]);
            }
        }

        return back()->with('success', 'Access saved');
    }

    public function storeRole(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40', Rule::unique('roles', 'name')],
            'copy_from' => ['nullable', Rule::exists('roles', 'name')],
        ]);

        $role = Role::create(['name' => $data['name']]);
        if ($data['copy_from'] ?? null) {
            // Copying Owner would hand out every key; allowed, since the creator already has them all.
            $role->syncPermissions(Role::findByName($data['copy_from'])->permissions);
        }
        Audit::log('access.changed', $role, ['role' => $role->name, 'created' => true, 'copy_from' => $data['copy_from'] ?? null]);

        return back()->with('success', 'Role added');
    }
}
