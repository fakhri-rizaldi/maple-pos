<?php

use App\Models\Ingredient;
use App\Models\Unit;
use Database\Seeders\DemoSeeder;

it('shows stock below zero in red with its own marker', function (int $width) {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');
    foreach ([['Frying oil', 'ml', -1500, 1000], ['Bun', 'pcs', 0, 10], ['Cheese', 'pcs', 5, 10]] as [$name, $unit, $stock, $min]) {
        (new Ingredient)->forceFill(['name' => $name, 'base_unit_id' => Unit::where('symbol', $unit)->firstOrFail()->id, 'stock_qty' => $stock, 'min_stock' => $min])->save();
    }
    $out = Ingredient::whereNull('archived_at')->where('is_active', true)->where('stock_qty', '<=', 0)->count();
    $label = 'Below zero, record the purchase';
    $row = fn (string $name) => "[...document.querySelectorAll('tbody tr')].find((r) => r.querySelector('.text-body-strong').textContent === '$name')";

    $page = visit('/ingredients')->resize($width, 900)
        ->assertSee("Out of stock $out")
        ->click('role=tab[name="Out of stock '.$out.'"]')
        ->fill('[placeholder="Search ingredients..."]', 'Bun')
        ->assertScript($row('Bun').".cells[1].textContent", '0 pcs')
        ->assertDontSee($label)
        ->fill('[placeholder="Search ingredients..."]', 'Frying')
        ->assertSee($label)
        ->assertScript($row('Frying oil').".cells[1].querySelector('.text-destructive').textContent", "−1,5 L$label")
        ->fill('[placeholder="Search ingredients..."]', '')
        ->click('role=tab[name="Below zero 1"]')
        ->assertScript("[...document.querySelectorAll('tbody tr .text-body-strong:first-child')].map((e) => e.textContent).filter((t) => !t.startsWith('Rp')).join()", 'Frying oil')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
    if ($width < 1280) {
        $page->assertScript("[...document.querySelectorAll('[role=tab]')].every((t) => t.getBoundingClientRect().height >= 40)");
    }
    $page->assertNoJavaScriptErrors();
})->with([375, 800, 1024, 1440]);

it('keeps the status tabs inside the page with every tab showing', function (int $width) {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');
    foreach ([['Frying oil', -1500, true, null], ['Old syrup', 5, false, null], ['Old sauce', 5, false, now()]] as [$name, $stock, $active, $archived]) {
        (new Ingredient)->forceFill(['name' => $name, 'base_unit_id' => Unit::where('symbol', 'ml')->firstOrFail()->id, 'stock_qty' => $stock, 'min_stock' => 10, 'is_active' => $active, 'archived_at' => $archived])->save();
    }

    visit('/ingredients')->resize($width, 900)
        ->assertSee('Below zero 1')->assertSee('Inactive 1')->assertSee('Archived 1')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertScript("(() => { const l = document.querySelector('[role=tablist][aria-label=\"Stock status\"]'); return l.getBoundingClientRect().right <= l.closest('.shadow-e1').getBoundingClientRect().right; })()")
        ->assertScript("[...document.querySelectorAll('[role=tab]')].every((t) => t.getBoundingClientRect().height >= 40)")
        ->click('role=tab[name="Archived 1"]')->assertSee('Old sauce')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertNoJavaScriptErrors();
})->with([768, 800]);
