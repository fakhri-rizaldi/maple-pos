<?php

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(fn () => $this->seed(PermissionSeeder::class));

function withRole(string $role): User
{
    return tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
}

it('seeds exactly 38 permissions and the three roles', function () {
    expect(Permission::count())->toBe(38)
        ->and(Role::findByName('Owner')->permissions)->toHaveCount(38)
        ->and(Role::findByName('Kasir')->permissions->pluck('name')->sort()->values()->all())->toBe(collect([
            'pos.order', 'pos.accept_qr', 'pos.mark_served', 'pos.void_before_kitchen', 'pos.discount', 'pos.shift',
            'reports.orders', 'reports.dashboard', 'settings.printer',
        ])->sort()->values()->all())
        ->and(Role::findByName('Dapur')->permissions->pluck('name')->sort()->values()->all())->toBe(collect([
            'kitchen.view', 'kitchen.update', 'stock.receive', 'stock.waste', 'stock.opname', 'stock.replace_shared',
        ])->sort()->values()->all());
});

it('owner role always has every permission and cannot be edited', function () {
    $this->actingAs(withRole('Owner'))
        ->put('/access', ['roles' => ['Owner' => ['pos.order']]])
        ->assertForbidden();

    expect(Role::findByName('Owner')->permissions)->toHaveCount(38);
});

it('owner ticks a permission for Kasir', function () {
    $owner = withRole('Owner');
    $keys = Role::findByName('Kasir')->permissions->pluck('name')->push('pos.approve_void')->all();

    $this->actingAs($owner)->put('/access', ['roles' => ['Kasir' => $keys]])->assertRedirect();

    expect(Role::findByName('Kasir')->hasPermissionTo('pos.approve_void'))->toBeTrue();
    expect(AuditLog::where('action', 'access.changed')->where('user_id', $owner->id)->exists())->toBeTrue();
});

it('rejects unknown permission keys', function () {
    $this->actingAs(withRole('Owner'))
        ->put('/access', ['roles' => ['Kasir' => ['nope.nope']]])
        ->assertSessionHasErrors('roles.Kasir.0');
});

it('creates a role copied from another', function () {
    $this->actingAs(withRole('Owner'))
        ->post('/access/roles', ['name' => 'Shift lead', 'copy_from' => 'Kasir'])
        ->assertRedirect();

    expect(Role::findByName('Shift lead')->permissions)->toHaveCount(9);
});

it('blocks Kasir and Dapur from users and access pages', function (string $role) {
    $this->actingAs(withRole($role));

    $this->get('/users')->assertForbidden();
    $this->get('/access')->assertForbidden();
    $this->put('/access', ['roles' => []])->assertForbidden();
})->with(['Kasir', 'Dapur']);

it('shows the access page to the owner', function () {
    $this->actingAs(withRole('Owner'))->get('/access')->assertOk();
});

it('shares only the sidebar items the user may open', function () {
    $leaves = function (array $nodes) use (&$leaves) {
        return collect($nodes)->flatMap(fn ($n) => isset($n['children']) ? $leaves($n['children']) : [$n])->all();
    };
    $titles = fn (User $u) => collect($leaves($this->actingAs($u)->get('/dashboard')->viewData('page')['props']['nav']))->pluck('title')->all();

    expect($titles(withRole('Owner')))->toBe(['Dashboard', 'POS Menu', 'Kitchen Display', 'Menu List', 'Order History', 'Order TV Display', 'Promotions', 'Shift Logs', 'Attendance', 'Insights & Forecast', 'Sales Report', 'Customers', 'Master Ingredients', 'Operating costs', 'Parameters', 'Goods Receipt', 'Stock History', 'Stock Opname', 'Suppliers', 'Tables', 'User Access (RBAC)', 'Users', 'Settings'])
        ->and($titles(withRole('Kasir')))->toBe(['Dashboard', 'POS Menu', 'Order History', 'Shift Logs', 'Settings'])
        ->and($titles(withRole('Dapur')))->toBe(['Dashboard', 'Kitchen Display', 'Goods Receipt', 'Stock Opname', 'Settings']);
});

// "Shift lead": may manage users and access, but holds only part of the permissions.
function shiftLead(): User
{
    Role::findOrCreate('Shift lead')->syncPermissions(['master.users', 'settings.access', 'pos.order', 'pos.discount']);

    return withRole('Shift lead');
}

it('stops a non-owner creating or promoting an Owner', function () {
    $lead = shiftLead();
    $kasir = withRole('Kasir');

    $this->actingAs($lead)->post('/users', ['name' => 'X', 'username' => 'xx', 'role' => 'Owner', 'pin' => '123456'])->assertForbidden();
    $this->put("/users/{$kasir->id}", ['name' => 'K', 'username' => 'kk', 'role' => 'Owner', 'is_active' => true])->assertForbidden();
    expect(User::where('username', 'xx')->exists())->toBeFalse()->and($kasir->fresh()->hasRole('Owner'))->toBeFalse();
});

it('stops a non-owner touching an Owner account', function () {
    $owner = withRole('Owner');
    $this->actingAs(shiftLead());

    $this->post("/users/{$owner->id}/reset-pin", ['pin' => '111111'])->assertForbidden();
    $this->delete("/users/{$owner->id}")->assertForbidden();
    $this->put("/users/{$owner->id}", ['name' => 'a', 'username' => 'a1', 'role' => 'Kasir', 'is_active' => true])->assertForbidden();
    expect($owner->fresh()->verifyPin('111111'))->toBeFalse()->and($owner->fresh()->is_active)->toBeTrue();
});

it('lets a non-owner assign only roles within their own permissions', function () {
    $lead = shiftLead();
    $this->actingAs($lead);

    // Dapur holds kitchen/stock keys the lead lacks; Kasir has pos.shift, reports.orders, ... they lack too.
    $this->post('/users', ['name' => 'D', 'username' => 'dd', 'role' => 'Dapur', 'pin' => '123456'])->assertForbidden();

    Role::findOrCreate('Greeter')->syncPermissions(['pos.order']);
    $this->post('/users', ['name' => 'G', 'username' => 'gg', 'role' => 'Greeter', 'pin' => '123456'])->assertRedirect();
});

it('stops a non-owner granting permissions they do not hold or editing their own role', function () {
    $this->actingAs(shiftLead());
    Role::findOrCreate('Greeter')->syncPermissions(['pos.order']);

    $this->put('/access', ['roles' => ['Greeter' => ['pos.order', 'pos.approve_void']]])->assertForbidden();
    $this->put('/access', ['roles' => ['Shift lead' => ['master.users', 'settings.access', 'pos.order', 'pos.discount', 'stock.receive']]])->assertForbidden();
    $this->put('/access', ['roles' => ['Shift lead' => ['master.users']]])->assertForbidden();
    expect(Role::findByName('Greeter')->hasPermissionTo('pos.approve_void'))->toBeFalse();

    $this->put('/access', ['roles' => ['Greeter' => ['pos.order', 'pos.discount']]])->assertRedirect();
    expect(Role::findByName('Greeter')->hasPermissionTo('pos.discount'))->toBeTrue();
});

it('allows copy_from only a role within the actor permissions', function () {
    $this->actingAs(shiftLead());

    $this->post('/access/roles', ['name' => 'Copy Owner', 'copy_from' => 'Owner'])->assertForbidden();
    $this->post('/access/roles', ['name' => 'Copy Kasir', 'copy_from' => 'Kasir'])->assertForbidden();
    expect(Role::where('name', 'like', 'Copy%')->exists())->toBeFalse();
});

it('returns 422 for an unknown role name on access update', function () {
    $this->actingAs(withRole('Owner'))->put('/access', ['roles' => ['Ghost' => ['pos.order']]])->assertSessionHasErrors('roles.Ghost');
});

it('gives the dashboard sales permission to the Owner and Kasir roles that already exist, and keeps their other edits', function () {
    Role::findByName('Kasir')->revokePermissionTo(['reports.dashboard', 'pos.discount']);
    (require database_path('migrations/2026_12_17_000012_grant_reports_dashboard.php'))->up();

    expect(Role::findByName('Kasir')->hasPermissionTo('reports.dashboard'))->toBeTrue()
        ->and(Role::findByName('Kasir')->hasPermissionTo('pos.discount'))->toBeFalse()
        ->and(Role::findByName('Dapur')->hasPermissionTo('reports.dashboard'))->toBeFalse();
});

it('deletes a role nobody has and forgets its notification ticks', function () {
    $owner = withRole('Owner');
    $role = Role::create(['name' => 'Shift lead'])->givePermissionTo('pos.order');
    Setting::put('notify_matrix', ['order_ready' => ['Kasir', 'Shift lead']]);

    $this->actingAs($owner)->delete("/access/roles/{$role->id}")->assertRedirect()->assertSessionHasNoErrors();

    expect(Role::where('name', 'Shift lead')->exists())->toBeFalse()
        ->and(Setting::get('notify_matrix'))->toBe(['order_ready' => ['Kasir']])
        ->and(AuditLog::where('action', 'access.changed')->latest('id')->first()->toArray())->toHaveKey('user_id', $owner->id);
});

it('keeps a role that still has users, and the built-in roles', function () {
    Role::create(['name' => 'Shift lead']);
    withRole('Shift lead');
    $this->actingAs(withRole('Owner'));

    $this->delete('/access/roles/'.Role::findByName('Shift lead')->id)->assertSessionHasErrors('role');
    foreach (['Owner', 'Kasir', 'Dapur'] as $name) {
        $this->delete('/access/roles/'.Role::findByName($name)->id)->assertForbidden();
    }

    expect(Role::count())->toBe(4);
});

it('lets a manager without the Owner role delete only weaker roles, never their own', function () {
    $manager = Role::create(['name' => 'Manager'])->givePermissionTo('settings.access', 'pos.order');
    $weak = Role::create(['name' => 'Helper'])->givePermissionTo('pos.order');
    $strong = Role::create(['name' => 'Auditor'])->givePermissionTo('reports.sales');
    $this->actingAs(withRole('Manager'));

    $this->delete("/access/roles/{$manager->id}")->assertForbidden();
    $this->delete("/access/roles/{$strong->id}")->assertForbidden();
    $this->delete("/access/roles/{$weak->id}")->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs(withRole('Kasir'))->delete("/access/roles/{$strong->id}")->assertForbidden();

    expect(Role::pluck('name')->sort()->values()->all())->toBe(['Auditor', 'Dapur', 'Kasir', 'Manager', 'Owner']);
});

it('stops a non-owner stripping keys they hold from a role that outranks them', function () {
    $this->actingAs(shiftLead());
    // Head holds pos.order (which the shift lead has too) plus reports.sales, which the shift lead does not.
    Role::findOrCreate('Head')->syncPermissions(['pos.order', 'reports.sales']);

    $this->put('/access', ['roles' => ['Head' => ['reports.sales']]])->assertForbidden();
    expect(Role::findByName('Head')->hasPermissionTo('pos.order'))->toBeTrue();
});
