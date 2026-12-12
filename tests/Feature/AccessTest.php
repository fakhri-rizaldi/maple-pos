<?php

use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(fn () => $this->seed(PermissionSeeder::class));

function withRole(string $role): User
{
    return tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
}

it('seeds exactly 35 permissions and the three roles', function () {
    expect(Permission::count())->toBe(35)
        ->and(Role::findByName('Owner')->permissions)->toHaveCount(35)
        ->and(Role::findByName('Kasir')->permissions->pluck('name')->sort()->values()->all())->toBe(collect([
            'pos.order', 'pos.accept_qr', 'pos.mark_served', 'pos.void_before_kitchen', 'pos.discount', 'pos.shift',
            'reports.orders', 'settings.printer',
        ])->sort()->values()->all())
        ->and(Role::findByName('Dapur')->permissions->pluck('name')->sort()->values()->all())->toBe(collect([
            'kitchen.view', 'kitchen.update', 'stock.receive', 'stock.waste', 'stock.opname', 'stock.history',
        ])->sort()->values()->all());
});

it('owner role always has every permission and cannot be edited', function () {
    $this->actingAs(withRole('Owner'))
        ->put('/access', ['roles' => ['Owner' => ['pos.order']]])
        ->assertForbidden();

    expect(Role::findByName('Owner')->permissions)->toHaveCount(35);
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

    expect(Role::findByName('Shift lead')->permissions)->toHaveCount(8);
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
    $titles = fn (User $u) => collect($this->actingAs($u)->get('/dashboard')->viewData('page')['props']['nav'])
        ->flatMap(fn ($n) => $n['children'] ?? [$n])->pluck('title')->all();

    expect($titles(withRole('Owner')))->toBe(['Dashboard', 'Users', 'User Access'])
        ->and($titles(withRole('Kasir')))->toBe(['Dashboard']);
});
