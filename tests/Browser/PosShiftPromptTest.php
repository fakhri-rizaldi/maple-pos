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

it('has no close X on the start-shift dialog, only Cancel, Esc and the form', function (int $width, int $height) {
    actingAsDemo('tazrin');
    $page = visit('/pos')->resize($width, $height)->assertSee('Opening cash')
        ->assertScript('[...document.querySelectorAll("[role=dialog] button")].some(b => /^close$/i.test(b.textContent.trim()))', false)
        ->assertScript('(() => { const r = document.querySelector("[role=dialog]").getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight })()', true)
        ->assertScript('(() => { const b = [...document.querySelectorAll("[role=dialog] button")].find(b => b.textContent.trim() === "Cancel").getBoundingClientRect(); return b.height >= 40 || innerWidth >= 1280 })()', true)
        ->assertScript('document.documentElement.scrollWidth <= innerWidth', true);
    $page->keys('[role=dialog]', 'Escape')->assertDontSee('Opening cash')->assertNoJavaScriptErrors();

    visit('/pos')->resize($width, $height)->assertSee('Opening cash')
        ->click('[role=dialog] button:has-text("Cancel")')->assertDontSee('Opening cash')->assertNoJavaScriptErrors();
})->with([[375, 812], [800, 1280], [1024, 768], [1440, 900]]);
