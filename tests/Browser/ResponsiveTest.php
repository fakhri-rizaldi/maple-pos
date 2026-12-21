<?php

use App\Models\User;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\MenuItem;
use App\Models\Ingredient;
use App\Models\Opname;
use App\Models\Order;
use App\Services\OpnameService;
use App\Models\Table;
use App\Services\BusinessDay;
use App\Services\Numbers;
use App\Services\OrderService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

const NO_SIDEWAYS_SCROLL = 'document.documentElement.scrollWidth <= window.innerWidth';

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    openShift(User::firstWhere('username', 'tazrin'));
    alwaysOpen();
});

it('lays out the staff screens without sideways scrolling', function (int $width, int $height) {
    $size = "{$width}x{$height}";
    visit('/login')->resize($width, $height)->assertSee('Welcome back')->assertScript(NO_SIDEWAYS_SCROLL)->screenshot(true, "login-$size");

    $hendra = actingAsDemo('hendra');
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Rina', 'lines' => [
        ['menu_item_id' => MenuItem::firstWhere('name', 'Cheese Burger')->id, 'qty' => 2],
        ['menu_item_id' => MenuItem::firstWhere('name', 'Iced Orange')->id, 'qty' => 1, 'choice_ids' => [MenuItem::firstWhere('name', 'Iced Orange')->optionGroups->first()->choices->first()->id]],
    ]], $hendra, (string) Str::uuid());
    // A draft receipt with one line, like a delivery being typed in.
    $draft = GoodsReceipt::create(['number' => sprintf('GR-%04d', Numbers::next('goods_receipt', '2000-01-01')), 'received_on' => BusinessDay::date()->toDateString(), 'user_id' => $hendra->id]);
    $draft->lines()->create(GoodsReceiptLine::first()->only('ingredient_id', 'purchase_unit_id', 'qty', 'price', 'line_total', 'base_qty'));

    $page = visit('/dashboard')->resize($width, $height);
    foreach ([['dashboard', 'dashboard', 'Dashboard'], ['pos', 'pos', $width >= 1024 ? 'Order Summary' : 'Open bills'], ['kitchen', 'kitchen', 'Kitchen Display'], ['menu', 'menu', 'Cheese Burger'],
        ['ingredients', 'ingredients', 'Cheddar slice'], ["goods-receipts/{$draft->id}", 'goods-receipt-form', $draft->number], ['tables', 'tables', 'T12'], ['users', 'users', 'Tazrin Nahar']] as [$path, $name, $text]) {
        $page->navigate("/$path")->assertSee($text)->assertScript(NO_SIDEWAYS_SCROLL)->screenshot(true, "$name-$size");
    }

    $page->navigate('/pos')->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment')
        ->assertSee('Discount (whole bill)')->assertScript(NO_SIDEWAYS_SCROLL)->screenshot(false, "payment-$size")
        ->assertNoJavaScriptErrors();
})->with([[1024, 768], [768, 1024], [1440, 900]]);

it('fits the guest menu and order status on a phone', function () {
    $page = visit('/t/'.Table::firstWhere('name', 'T4')->qr_token)->resize(390, 844)
        ->assertSee('Cheese Burger')->assertScript(NO_SIDEWAYS_SCROLL)->screenshot(true, 'guest-menu-390x844')
        ->assertScript("document.querySelector('img[src^=\"/storage/menu/\"]').naturalWidth > 0")
        // Scrolled to the end, the last card clears the fixed cart bar.
        ->assertScript("(scrollTo(0, document.body.scrollHeight), document.querySelector('[aria-label=\"Add Strawberry Cupcake\"]').getBoundingClientRect().bottom <= document.querySelector('[data-test=cart-bar]').getBoundingClientRect().top)")
        ->screenshot(false, 'guest-menu-end-390x844')
        ->click('[aria-label="Add Cheese Burger"]')->click('Extra cheese')->click('[role=dialog] button:has-text("Add ·")')
        ->click('button:has-text("Cart · 1")')->fill('internal:label="Your name"i', 'Rina')->screenshot(false, 'guest-cart-390x844')
        ->click('Send order')->assertSee('Sent to the cashier, waiting to be accepted')
        ->assertScript(NO_SIDEWAYS_SCROLL)->screenshot(true, 'guest-status-390x844');

    // "My orders" (this phone's orders, before tax) replaced the table's bill.
    OrderService::accept(Order::first(), actingAsDemo('tazrin'));
    $page->assertSee('My orders')->assertSee('Your total')->assertSee('Rp 40.000')->assertDontSee("My table's bill")->screenshot(false, 'guest-my-orders-390x844')
        ->assertNoJavaScriptErrors();
});

it('gives the Owner phone-sized touch targets on the report and stock screens', function () {
    actingAsDemo('hendra');
    // Visible buttons, tabs and link-buttons in the page content (not the sidebar) must be at least 40px tall.
    $small = <<<'JS'
(() => [...document.querySelectorAll('main button, main [role=tab], main a[class*=button]')]
    .filter(e => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(e).visibility !== 'hidden' && !e.closest('[aria-hidden=true]') && !e.closest('table'); })
    .filter(e => e.getBoundingClientRect().height < 39.5).map(e => e.textContent.trim().slice(0, 20) + ' ' + e.getAttribute('aria-label') + ' ' + Math.round(e.getBoundingClientRect().height)).join('|'))()
JS;

    $page = visit('/dashboard')->resize(375, 812);
    foreach (['dashboard', 'reports/insights', 'reports/sales', 'orders', 'stock-history', 'reports/attendance', 'customers', 'stock-opname', 'goods-receipts'] as $path) {
        $page->navigate("/$path")->assertScript(NO_SIDEWAYS_SCROLL)->assertScript($small, '')->screenshot(false, 'owner-'.str_replace('/', '-', $path).'-375');
    }
    $page->assertNoJavaScriptErrors();
});

it('lets the Owner review and approve a stock count on a phone', function () {
    $counter = actingAsDemo('budi');
    $ing = Ingredient::where('is_active', true)->orderBy('name')->firstOrFail();
    $o = OpnameService::start($counter, 'Phone count', 'all', [$ing->id]);
    OpnameService::saveCount($o, [$o->lines()->firstOrFail()->id => ['counted_qty' => $ing->stock_qty - 2, 'note' => null]], true);
    actingAsDemo('hendra');

    visit("/stock-opname/{$o->id}")->resize(375, 812)
        ->assertSee('System')->assertSee('Counted')->assertSee('Difference')->assertScript(NO_SIDEWAYS_SCROLL)
        ->assertScript("(b => b.left >= 0 && b.right <= innerWidth && b.bottom <= innerHeight)([...document.querySelectorAll('button')].find(e => e.textContent.includes('Approve and post')).getBoundingClientRect())")
        ->resize(360, 800)->assertScript("[...document.querySelectorAll('button')].filter(e => /Recount items|Approve and post/.test(e.textContent)).length === 2 && [...document.querySelectorAll('button')].filter(e => /Recount items|Approve and post/.test(e.textContent)).every(e => e.getBoundingClientRect().left >= 0 && e.getBoundingClientRect().right <= innerWidth && e.scrollWidth <= e.clientWidth)")
        ->resize(375, 812)->assertScript("document.querySelector('ul [aria-label=\"Reason for {$ing->name}\"]').getBoundingClientRect().height >= 39.5")
        ->click("ul [aria-label=\"Reason for {$ing->name}\"]")->click('internal:role=option[name="Counting error"s]')
        ->click('Approve and post')->assertSee('Posted')->screenshot(false, 'opname-review-375')->assertNoJavaScriptErrors();

    expect($o->fresh()->status)->toBe('posted');
});

it('shows goods receipts on a phone: list fits, posted lines as cards', function () {
    actingAsDemo('hendra');
    $supplier = App\Models\Supplier::create(['name' => 'Perusahaan Dagang Sumber Rejeki Makmur Sentosa Abadi Jaya', 'lead_time_days' => 1]);
    $receipt = GoodsReceipt::where('status', 'posted')->firstOrFail();
    $receipt->update(['supplier_id' => $supplier->id]);
    $line = $receipt->lines()->with('ingredient')->firstOrFail();

    visit('/goods-receipts')->resize(375, 812)->assertSee('Posted')->assertScript(NO_SIDEWAYS_SCROLL)
        ->assertScript("(b => b.left >= 0 && b.right <= innerWidth)(document.querySelector('[aria-label=\"Filter by supplier\"]').getBoundingClientRect())")
        ->assertScript("[...document.querySelectorAll('td')].filter(c => c.textContent.includes('Sumber Rejeki')).every(c => c.getBoundingClientRect().height > 56)")
        ->assertScript("(b => b.right <= innerWidth)(document.querySelector('table').closest('.rounded-xl').getBoundingClientRect())")
        ->assertNoJavaScriptErrors();

    visit("/goods-receipts/{$receipt->id}")->resize(375, 812)->assertScript(NO_SIDEWAYS_SCROLL)
        ->assertScript("(l => l && l.textContent.includes('{$line->ingredient->name}') && l.textContent.includes('Rp') && l.getBoundingClientRect().right <= innerWidth)(document.querySelector('ul[aria-label=\"Receipt lines\"] li'))")
        ->assertNoJavaScriptErrors();
});

it('fits attendance, shift cards and dashboard hour labels on a phone', function () {
    actingAsDemo('hendra');

    visit('/reports/attendance')->resize(375, 812)->assertSee('Attendance')->assertScript(NO_SIDEWAYS_SCROLL)
        ->assertScript("(p => p.getBoundingClientRect().height <= 3 * parseFloat(getComputedStyle(p).lineHeight) + 1)(document.querySelector('h1').parentElement.querySelector('p') ?? [...document.querySelectorAll('p')].find(e => e.textContent.includes('late = more than')))")
        ->assertScript("[...document.querySelectorAll('[aria-label=\"Previous week\"],[aria-label=\"Next week\"]')].every(b => b.getBoundingClientRect().height >= 39.5)")
        ->assertNoJavaScriptErrors();

    visit('/shifts')->resize(375, 812)->assertScript(NO_SIDEWAYS_SCROLL)
        ->assertScript("(l => l && l.textContent.includes('Difference') && l.getBoundingClientRect().right <= innerWidth)(document.querySelector('ul[aria-label=\"Shifts\"] li'))")
        ->assertNoJavaScriptErrors();

    visit('/dashboard')->resize(375, 812)->wait(1)->assertScript(NO_SIDEWAYS_SCROLL)
        ->assertScript("(n => n >= 2 && n <= 7)(document.querySelectorAll('[role=img][aria-label=\"Sales by hour\"] svg text').length)")
        ->assertNoJavaScriptErrors();
});

it('wraps the Sales report KPI cards cleanly at every width', function (int $width, int $height) {
    actingAsDemo('hendra');
    // Six cards, none wider than the viewport, none with clipped text, no row taller than its neighbours' needs.
    $cards = "[...document.querySelectorAll('.grid.grid-cols-2 > div')]";

    visit('/reports/sales')->resize($width, $height)->assertSee('Portions sold')->assertScript(NO_SIDEWAYS_SCROLL)
        ->assertScript("$cards.length === 6 && $cards.every(c => { const r = c.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && c.scrollWidth <= c.clientWidth && [...c.children].every(k => k.scrollWidth <= k.clientWidth + 1); })")
        ->screenshot(false, "sales-kpis-$width")->assertNoJavaScriptErrors();
})->with([[375, 812], [744, 1133], [1024, 768], [1280, 800], [1440, 900]]);
