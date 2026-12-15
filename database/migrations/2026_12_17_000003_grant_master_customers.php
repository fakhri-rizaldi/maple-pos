<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// Owner and Admin already exist on staging: give them the new Customers permission (the seeder only creates it, and only for Owner).
return new class extends Migration
{
    public function up(): void
    {
        Permission::findOrCreate('master.customers', 'web');
        Role::whereIn('name', ['Owner', 'Admin'])->get()->each(fn (Role $r) => $r->givePermissionTo('master.customers'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}
};
