<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// New permissions for existing roles: the seeder only fills roles it creates.
return new class extends Migration
{
    public function up(): void
    {
        foreach (['costs.manage' => ['Owner'], 'stock.replace_shared' => ['Owner', 'Dapur']] as $permission => $roles) {
            Permission::findOrCreate($permission, 'web');
            Role::whereIn('name', $roles)->get()->each(fn (Role $r) => $r->givePermissionTo($permission));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}
};
