<?php

use App\Models\MenuItem;
use App\Models\StockMovement;
use Database\Seeders\DemoSeeder;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
});

// Everything in the dialog is wholly inside the viewport, nothing scrolls sideways, and below 1280 every control (the portion stepper aside) is 40px tall.
const WASTE_FITS = '(() => { const d = document.querySelector("[role=dialog]"); return d.scrollWidth <= d.clientWidth && [...d.querySelectorAll("input, button, [role=combobox]")].filter((e) => e.getClientRects().length).every((e) => { const r = e.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth; }); })()';
const WASTE_TOUCH = '[...document.querySelectorAll("[role=dialog] input, [role=dialog] button, [role=dialog] [role=combobox], [role=dialog] [role=radio]")].filter((e) => e.getClientRects().length && !e.closest("[aria-label^=Quantity]")).every((e) => e.getBoundingClientRect().height >= 39.5)';

it('wastes a dish from the dialog on a phone, tablet and desktop', function (string $path, int $width, int $height) {
    actingAsDemo($path === '/kitchen' ? 'budi' : 'hendra');
    $lines = MenuItem::firstWhere('name', 'Cheese Burger')->recipeLines()->count();
    $qty = 'document.querySelectorAll(\'[role=dialog] input[aria-label$="quantity"]\')';

    $page = visit($path)->resize($width, $height)->click('button:has-text("Log waste")')
        ->wait(0.6)->click('[role=radio]:has-text("Dish")')
        ->click('#waste-dish')->click('[role=option]:has-text("Cheese Burger")')
        ->assertScript("$qty.length === $lines && [...$qty].every((i) => parseFloat(i.value) > 0)")
        ->click('[aria-label="Add one portion"]')
        ->click('button:has-text("+ Add ingredient")')
        ->assertScript('document.querySelector("[role=dialog] output").textContent === "2"')
        ->assertScript(WASTE_FITS)
        ->assertScript('document.documentElement.scrollWidth <= innerWidth')
        ->assertScript($width < 1280 ? WASTE_TOUCH : 'true')
        ->click('[aria-label="Remove row '.($lines + 1).'"]')
        ->assertScript("$qty.length === $lines")
        ->click('#waste-reason')->click('[role=option]:first-child')
        ->click('[role=dialog] button[type=submit]')
        ->assertSee('Waste logged')->assertNoJavaScriptErrors();

    expect(StockMovement::where('type', 'waste_spoiled')->count())->toBe($lines)
        ->and(StockMovement::where('type', 'waste_spoiled')->first()->note)->toStartWith('2 × Cheese Burger · ');
})->with([
    'kitchen phone' => ['/kitchen', 375, 812],
    'kitchen tablet' => ['/kitchen', 800, 1280],
    'history tablet' => ['/stock-history', 800, 1280],
    'kitchen tablet portrait' => ['/kitchen', 744, 1133],
    'kitchen tablet landscape' => ['/kitchen', 1024, 768],
    'history phone' => ['/stock-history', 375, 812],
    'kitchen desktop' => ['/kitchen', 1440, 900],
    'history desktop' => ['/stock-history', 1440, 900],
]);
