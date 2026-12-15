<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// A blind Stock Opname count must not see balances; the Owner can re-grant it in User Access.
return new class extends Migration
{
    public function up(): void
    {
        $role = Role::where('name', 'Dapur')->first();
        // Fresh databases migrate before seeding: the permission may not exist yet.
        if ($role?->permissions->contains('name', 'stock.history')) {
            $role->revokePermissionTo('stock.history');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}
};
