<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// The cashier's dashboard shows today's sales, as in the design (user, 2026-12-16). Existing roles get it here: the seeder only fills new ones.
return new class extends Migration
{
    public function up(): void
    {
        Permission::findOrCreate('reports.dashboard', 'web');
        Role::whereIn('name', ['Owner', 'Kasir'])->get()->each(fn (Role $r) => $r->givePermissionTo('reports.dashboard'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}
};
