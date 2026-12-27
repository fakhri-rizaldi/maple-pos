<?php

use App\Models\OperatingCost;
use App\Models\OperatingCostCategory;
use App\Models\User;
use Database\Seeders\DemoSeeder;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    OperatingCost::query()->delete();
    $start = today()->startOfMonth()->subMonthNoOverflow();
    $row = fn (string $category, array $data) => OperatingCost::create($data + ['category_id' => costCategory($category), 'monthly_amount' => 0, 'active_from' => $start]);
    $row('Rent', ['name' => 'Shop rent', 'monthly_amount' => 8_000_000]);
    $row('Gas', ['name' => 'Gas LPG'])->months()->create(['month' => $start->toDateString(), 'amount' => 1_200_000]);
    $row('Salary', ['name' => 'Tazrin Nahar', 'user_id' => User::firstWhere('username', 'tazrin')->id, 'monthly_amount' => 4_000_000]);
    $equipment = OperatingCostCategory::create(['name' => 'Equipment', 'kind' => 'depreciation', 'sort' => 9]);
    OperatingCost::create(['name' => 'Stove', 'category_id' => $equipment->id, 'monthly_amount' => 0, 'asset_value' => 12_000_000, 'life_months' => 24, 'active_from' => $start]);
});

it('lists Operating costs under Master Data, not Reports', function (int $w, int $h) {
    actingAsDemo('hendra');
    $page = visit('/operating-costs')->resize($w, $h)->assertSee('Operating costs');
    if ($w < 768) {
        $page->click('[data-sidebar=trigger]');
    }
    $group = fn (string $title) => "[...document.querySelectorAll('[data-sidebar=menu-item]')].find((li) => li.querySelector('[data-sidebar=menu-button]')?.textContent.trim() === '{$title}')";
    // Open Reports so its items are in the page.
    $page->click('[data-sidebar=menu-button]:has-text("Reports")')
        ->assertScript('[...'.$group('Master Data').".querySelectorAll('[data-sidebar=menu-sub-button]')].some((a) => a.textContent.trim() === 'Operating costs')")
        ->assertScript('(() => { const li = '.$group('Reports')."; const t = [...li.querySelectorAll('[data-sidebar=menu-sub-button]')].map((a) => a.textContent.trim()); return t.includes('Sales Report') && !t.includes('Operating costs'); })()")
        ->assertNoJavaScriptErrors();
})->with([[375, 812], [1440, 900]]);

it('shows each category kind with its own fields and the month total', function (int $w, int $h) {
    $this->travelTo(today()->startOfMonth()->addDays(24)->setTime(12, 0)); // Mid-month: a running cost is ended, not deleted.
    actingAsDemo('hendra');
    $month = today()->format('F Y');
    $page = visit('/operating-costs')->resize($w, $h)
        // 8.000.000 + 1.200.000 carried forward + 4.000.000 + 500.000.
        ->assertSee('Rp 13.700.000')->assertSee('Total salaries')->assertSee('Prorated by days this month')->assertSee('Rp 500.000 a month')
        ->assertNoJavaScriptErrors()->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
    $page->screenshot(true, "operating-costs-{$w}");

    $page->click('[aria-label="Edit Shop rent"]')->assertSee('Monthly amount')->click('button:has-text("Cancel")');
    $page->click('[aria-label="Edit Gas LPG"]')->assertSee("Amount for {$month}")
        ->assertScript('document.querySelector("[role=dialog] input[inputmode=numeric]").placeholder === "Rp 1.200.000" && document.querySelector("[role=dialog] input[inputmode=numeric]").value === ""')
        ->click('button:has-text("Cancel")');
    $page->click('[aria-label="Edit Stove"]')->assertSee('Asset value')->assertSee('Useful life (months)')->assertSee('Rp 500.000 a month')->click('button:has-text("Cancel")');

    // Salary: add someone without a POS account, edit, delete.
    $page->click('button:has-text("Add employee")')->assertSee('Pick a staff member')->assertSee('Someone without a POS account')
        ->click('label:has-text("Someone without a POS account")')
        ->fill('internal:label="Name"i', 'Pak Udin')->fill('internal:label="Job title"i', 'Cleaner')->fill('internal:label="Monthly amount"i', '2000000')->fill('internal:label="Active from"i', today()->startOfMonth()->toDateString())
        ->click('[role=dialog] button[type=submit]')
        ->assertSee('Pak Udin')->assertSee('Cleaner')->assertSee('Rp 6.000.000');
    $page->click('[aria-label="Edit Pak Udin"]')->fill('internal:label="Name"i', 'Udin')->click('[role=dialog] button[type=submit]')->assertSee('Operating cost saved');
    // Udin has run since the 1st: ending him keeps the 24 days before today in the total.
    $total = 'Rp '.number_format(13_700_000 + round(2_000_000 * 24 / today()->daysInMonth), 0, ',', '.');
    $page->click('[aria-label="Edit Udin"]')->assertSee('Changing this corrects past months too.')
        ->assertSee('A new amount applies from today')
        ->fill('internal:label="Active from"i', today()->addMonthNoOverflow()->startOfMonth()->toDateString())
        ->assertSee('A new amount applies from '.today()->addMonthNoOverflow()->startOfMonth()->format('j F Y'))
        ->click('[role=dialog] button:has-text("End this cost")')->assertSee('It stays in past months and stops from today.')
        ->click('[role=dialog] button:has-text("End cost")')
        ->assertSee('Operating cost ended')->assertSee(today()->subDay()->toDateString())->assertSee($total);
    // An ended cost can still be deleted for good: past months lose it, so the total drops back.
    $page->click('[aria-label="Edit Udin"]')->assertSee('This cost has ended')->assertDontSee('End this cost')
        ->click('[role=dialog] button:has-text("Delete")')->assertSee('past totals and profit change')
        ->click('[role=dialog] button:has-text("Delete")')->assertSee('Operating cost deleted')->assertDontSee('Udin')->assertSee('Rp 13.700.000');
    $total = 'Rp 13.700.000';

    // One that starts today is simply deleted.
    $page->click('button:has-text("Add employee")')->click('label:has-text("Someone without a POS account")')
        ->fill('internal:label="Name"i', 'Bu Sari')->fill('internal:label="Monthly amount"i', '1000000')->click('[role=dialog] button[type=submit]')
        ->click('[aria-label="Edit Bu Sari"]')->click('[role=dialog] button:has-text("Delete")')->assertSee('deleted for good')
        ->click('[role=dialog] button:has-text("Delete")')->assertSee('Operating cost deleted')->assertDontSee('Bu Sari')->assertSee($total);

    // A category in use stays.
    $page->click('[aria-label="Edit category Rent"]')->click('[role=dialog] button:has-text("Delete")')->assertSee('Move or delete its costs first')
        ->assertNoJavaScriptErrors();
})->with([[375, 812], [1440, 900]]);

it('switches the month', function () {
    actingAsDemo('hendra');
    $previous = today()->startOfMonth()->subMonthNoOverflow();
    visit('/operating-costs')->resize(1440, 900)->assertSee(today()->format('F Y'))
        ->click('[aria-label="Previous month"]')->assertSee($previous->format('F Y'))->assertSee('Rp 13.700.000')
        ->click('[aria-label="Previous month"]')->assertSee($previous->subMonth()->format('F Y'))->assertSee('No operating costs')
        ->assertNoJavaScriptErrors();
});
