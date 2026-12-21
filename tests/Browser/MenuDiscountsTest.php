<?php

use App\Models\MenuDiscount;
use App\Models\MenuItem;
use Database\Seeders\DemoSeeder;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');
});

it('adds a discount in the Menu List and shows it as a row', function () {
    $page = visit('/menu')->resize(1440, 960)->click('role=tab[name=/Discounts/]')->assertSee('No discounts yet')
        ->click('button:has-text("Add discount")')
        ->fill('internal:label="Name"s', 'Happy hour')->fill('internal:label="Value"s', '20')
        ->click('internal:label="Iced Orange"i')->assertSee('1 item selected')
        ->click('[aria-label="Saturday"]')->click('[aria-label="Sunday"]')
        ->click('[aria-label="Hours"]')->click('internal:role=option[name="From – to"s]')
        ->fill('internal:label="From"s', '14:00')->fill('internal:label="To"s', '17:00')
        ->click('[role=dialog] button[type=submit]')->assertSee('Discount added')
        ->assertSee('−20%')->assertSee('Mon–Fri 14:00–17:00')->assertSee('Active');
    $page->assertNoJavaScriptErrors();

    $d = MenuDiscount::with('items')->sole();
    expect($d->type)->toBe('percent')->and($d->value)->toBe(20)->and($d->days)->toBe([1, 2, 3, 4, 5])->and($d->items->pluck('name')->all())->toBe(['Iced Orange']);
});

it('stays tappable on a tablet', function () {
    $page = visit('/menu')->resize(744, 1133)->click('role=tab[name=/Discounts/]')->assertScript("document.querySelector('[role=tab][aria-selected=true]').getBoundingClientRect().height >= 40")
        ->click('button:has-text("Add discount")')->assertSee('Add discount');
    // Every control in the sheet is at least 40px tall (the switch is 24px with a taller tap area, so its row counts).
    $page->assertScript("[...document.querySelectorAll('[role=dialog] input:not([type=checkbox]), [role=dialog] [role=combobox], [role=dialog] [role=radio], [role=dialog] button[type=submit], [role=dialog] button[aria-pressed]')].every((e) => e.getBoundingClientRect().height >= 40)")
        ->assertScript("[...document.querySelectorAll('[role=dialog] [role=checkbox], [role=dialog] [role=switch]')].every((e) => e.closest('label, div').getBoundingClientRect().height >= 40)")
        ->assertNoJavaScriptErrors();
});

it('edits and saves a promo whose item was archived later, and confirms before deleting', function () {
    $orange = MenuItem::firstWhere('name', 'Iced Orange');
    $d = MenuDiscount::create(['name' => 'Juice day', 'type' => 'percent', 'value' => 10, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $d->items()->attach([$orange->id, MenuItem::firstWhere('name', 'French Fries')->id]);
    $orange->update(['archived_at' => now()]);

    visit('/menu')->resize(1440, 960)->click('role=tab[name=/Discounts/]')->click('[aria-label="Edit Juice day"]')
        ->assertSee('Iced Orange')->assertSee('· archived')->assertSee('1 item selected')
        ->click('[role=dialog] button[type=submit]')->assertSee('Discount saved')
        ->click('[aria-label="Edit Juice day"]')->click('button:has-text("Delete discount")')
        ->assertSee('If it is on past orders it is switched off instead.')->click('button:has-text("Cancel")')
        ->assertNoJavaScriptErrors();

    expect($d->fresh()->items->pluck('name')->all())->toBe(['French Fries'])->and(MenuDiscount::count())->toBe(1);
});

it('opens the discount sheet by tapping a row or pressing Enter on it', function () {
    MenuDiscount::create(['name' => 'Juice day', 'type' => 'percent', 'value' => 10, 'days' => [1, 2, 3, 4, 5, 6, 7]])
        ->items()->attach(MenuItem::firstWhere('name', 'Iced Orange')->id);

    visit('/menu')->resize(1440, 960)->click('role=tab[name=/Discounts/]')
        ->click('tr:has-text("Juice day") td:first-child')->assertSee('Delete discount')->assertValue('internal:label="Name"s', 'Juice day')
        ->keys('[role=dialog]', 'Escape')->assertDontSee('Delete discount')
        ->keys('tbody tr[tabindex="0"]:first-child', 'Enter')->wait(0.5)->assertSee('Delete discount')
        ->assertNoJavaScriptErrors();
});
