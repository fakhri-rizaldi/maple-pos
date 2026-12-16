<?php

use App\Models\User;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Table;
use App\Services\OrderService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

function burgerAtT2(): array
{
    return ['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T2')->id, 'guest_name' => 'Lia',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'Cheese Burger')->id, 'qty' => 1, 'choice_ids' => []]]];
}

it('voids a pending line back into stock and a cooking line as waste with a supervisor PIN', function () {
    $this->seed(DemoSeeder::class);
    openShift(User::firstWhere('username', 'tazrin'));
    $patty = Ingredient::firstWhere('name', 'Beef patty');
    $stock = (float) $patty->stock_qty;
    $tazrin = actingAsDemo('tazrin');
    OrderService::place(burgerAtT2(), $tazrin, (string) Str::uuid());
    expect((float) $patty->fresh()->stock_qty)->toBe($stock - 1);

    // Pending: cashier and reason only, the patty goes back.
    $page = visit('/pos')->resize(1024, 768)
        ->click('button:has-text("Open bills")')->click('[role=dialog] button[aria-expanded]')->click('button:has-text("Void")')
        ->assertSee('Not cooked yet: stock goes back.')
        ->click('internal:role=checkbox[name="Cheese Burger"i]')->fill('internal:label="Reason"s', 'Guest changed mind')
        ->click('button[form="void-form"]')->assertSee('Void saved');
    expect((float) $patty->fresh()->stock_qty)->toBe($stock);

    // Cooking: a Kasir cannot approve (calm toast, no error modal), the Owner can; the patty is waste.
    $order = OrderService::place(burgerAtT2(), $tazrin, (string) Str::uuid());
    OrderService::advance($order, 'cooking', $tazrin);
    $page->navigate('/pos')
        ->click('button:has-text("Open bills")')->click('[role=dialog] button[aria-expanded]')->click('button:has-text("Void")')
        ->assertSee('supervisor PIN is needed')
        ->click('internal:role=checkbox[name="Cheese Burger"i]')->fill('internal:label="Reason"s', 'Dropped on the floor')
        ->fill('internal:label="Approver username"i', 'rafi')->type('[role=dialog] input[aria-label="Digit 1 of 6"]', '123456')
        ->click('button[form="void-form"]')->assertSee('This user cannot approve voids')->assertNotPresent('iframe')
        ->fill('internal:label="Approver username"i', 'hendra')
        ->click('button[form="void-form"]')->assertSee('Void saved')
        ->assertNoJavaScriptErrors();
    expect((float) $patty->fresh()->stock_qty)->toBe($stock - 1);

    actingAsDemo('hendra');
    // The ledger pages by 8, so each kind is read on its own tab.
    visit('/stock-history?type=waste')->assertSee('Waste (void)');
    visit('/stock-history?type=in')->assertSee('Return (void)');
});
