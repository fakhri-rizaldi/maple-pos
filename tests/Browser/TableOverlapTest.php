<?php

use App\Models\MenuItem;
use App\Models\Table;
use App\Services\OrderService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

/** Cells whose content runs past their own right edge, so it lies over the next column. */
const OVERLAPS = <<<'JS'
[...document.querySelectorAll('td, th')].filter((c) => {
    const edge = c.getBoundingClientRect().right + 2;
    return [...c.querySelectorAll('*')].some((e) => !e.closest('.sr-only, .truncate') && e.getBoundingClientRect().right > edge)
        || (() => { const r = document.createRange(); r.selectNodeContents(c); return !c.querySelector('.sr-only, .truncate') && r.getBoundingClientRect().right > edge; })();
}).map((c) => c.innerText.trim().replace(/\s+/g, ' '))
JS;

it('keeps every table column apart on common Windows laptop widths', function () {
    $this->seed(DemoSeeder::class);
    $owner = actingAsDemo('hendra');
    openShift($owner);
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::first()->id, 'guest_name' => 'Dimas', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'Cheese Burger')->id, 'qty' => 1, 'choice_ids' => []]]], $owner, (string) Str::uuid());

    $page = visit('/parameters');
    foreach (['/parameters?group=units', '/parameters?group=menu_categories', '/parameters?group=packaging', '/shifts', '/goods-receipts', '/stock-history', '/orders', '/customers'] as $path) {
        foreach ([1280, 1366] as $width) {
            $page->resize($width, 720)->navigate($path);
            expect($page->script(OVERLAPS))->toBe([], "$path at $width px");
        }
    }
});
