<?php

use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
});

it('asks a cashier without a shift to start one, and the banner stays after closing', function () {
    actingAsDemo('tazrin');
    visit('/pos')->resize(1280, 800)
        ->assertSee('Opening cash')
        ->keys('[role=dialog]', 'Escape')
        ->assertSee('No shift is open. Start one to take orders.')
        ->assertNoJavaScriptErrors();
});

it('shows no dialog when a shift is open', function () {
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    visit('/pos')->resize(1280, 800)->assertDontSee('Opening cash')->assertNoJavaScriptErrors();
});

it('does not prompt a user who may not open a shift', function () {
    Role::create(['name' => 'Taker', 'guard_name' => 'web'])->givePermissionTo(Permission::findByName('pos.order'));
    $user = actingAsDemo('tazrin');
    $user->syncRoles(['Taker']);
    visit('/pos')->resize(1280, 800)
        ->assertDontSee('Opening cash')->assertSee('Ask a cashier to start one')->assertNoJavaScriptErrors();
});

it('closes the dialog once the shift is started from it', function () {
    actingAsDemo('tazrin');
    visit('/pos')->resize(1280, 800)
        ->click('[role=dialog] button:has-text("Rp 500.000")')->click('[role=dialog] button:has-text("Start shift")')
        ->assertDontSee('Opening cash')->assertDontSee('No shift is open')
        ->click('[aria-label="Add French Fries"]')->click('[aria-label="Table"]')->click('internal:role=option[name="T5 · Main hall"s]')->fill('internal:label="Guest name"i', 'Rina')->click('Send to kitchen')->assertSee('Add menu items to start an order.')
        ->assertNoJavaScriptErrors();
});
