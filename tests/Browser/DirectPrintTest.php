<?php

use App\Models\BillFeedback;
use App\Models\Bundle;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\PaymentService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

/** A stand-in for QZ Tray (window.qzOff = not running), so a real one on this machine is never asked: answers its calls and keeps every print job in window.qzJobs. Other sockets stay real. */
const FAKE_QZ = <<<'JS'
(() => {
    const Real = window.WebSocket;
    window.qzJobs = [];
    class Fake extends EventTarget {
        constructor(url) { super(); this.url = url; this.readyState = 0; setTimeout(() => { this.readyState = window.qzOff ? 3 : 1; this.dispatchEvent(new Event(window.qzOff ? 'error' : 'open')); }); }
        send(raw) {
            if (raw === 'ping') return;
            const m = JSON.parse(raw);
            if (m.call === 'print') window.qzJobs.push({ printer: m.params.printer.name, text: m.params.data.map((d) => d.data ?? d).join('') });
            const result = { getVersion: '2.2.5', 'printers.getDefault': 'Office Laser', 'printers.find': ['Office Laser', 'iWare XS-80'] }[m.call] ?? null;
            setTimeout(() => this.onmessage({ data: JSON.stringify({ uid: m.uid, result }) }));
        }
        close() {}
    }
    window.WebSocket = new Proxy(Real, { construct: (T, args) => (/:8(18|28)[123]/.test(args[0]) ? new Fake(args[0]) : new T(...args)) });
})()
JS;

const QZ_ON = "localStorage.setItem('maple.printer', JSON.stringify({ connection: 'qz', printer: 'iWare XS-80' }))";

it('connects to QZ Tray in Settings, picks the printer and sends a test receipt', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('tazrin');
    $page = visit('/settings?section=printer')->resize(1440, 960);
    $page->script(FAKE_QZ);

    $page->assertSee('Browser print')
        ->click('#connection')->click('[role=option]:has-text("QZ Tray")')->assertSee('Office Laser · connected')
        ->click('#printer')->click('[role=option]:has-text("iWare XS-80")')->assertSee('iWare XS-80 · connected')
        ->click('button:has-text("Test print")')->assertSee('Last test print today');

    $job = $page->script('window.qzJobs')[0];
    expect($job['printer'])->toBe('iWare XS-80')
        ->and($job['text'])->toStartWith("\x1Bp\x00\x19\x78\x1B@\x1DL\x00\x00")
        ->toContain('TOTAL'.str_repeat(' ', 48 - 5 - 10).'Rp 165.000')
        ->toEndWith("\x1DV\x01");
});

it('prints a takeaway receipt through QZ Tray right after payment, once', function () {
    $this->seed(DemoSeeder::class);
    $user = actingAsDemo('tazrin');
    openShift($user);
    $page = visit('/pos')->resize(1024, 768);
    $page->script(QZ_ON);
    $page->script(FAKE_QZ);

    $page->click('internal:role=radio[name="Takeaway"s]')
        ->click('[aria-label="Add Cheese Burger"]')->click('[role=dialog] button:has-text("Add ·")')
        ->fill('internal:label="Name for pickup"i', 'Dimás')
        ->click('button:has-text("Pay now")')->click('Exact')->click('button:has-text("Pay Rp")')
        ->assertSee('Pickup number');
    $page->script('new Promise((r) => setTimeout(r, 1500))');

    $jobs = $page->script('window.qzJobs');
    expect($jobs)->toHaveCount(1)->and($jobs[0]['text'])->toContain('T-001 - Dimas')->toContain('Cheese Burger')->toContain('PAID');
});

it('falls back to the browser dialog when QZ Tray is not running', function () {
    $this->seed(DemoSeeder::class);
    openShift(actingAsDemo('tazrin'));
    $page = visit('/pos')->resize(1024, 768);
    $page->script(QZ_ON);
    $page->script('window.qzOff = true');
    $page->script(FAKE_QZ);
    $page->script('void (window.print = () => { window.printed = (window.printed ?? 0) + 1 })');

    $page->click('internal:role=radio[name="Takeaway"s]')
        ->click('[aria-label="Add Cheese Burger"]')->click('[role=dialog] button:has-text("Add ·")')
        ->fill('internal:label="Name for pickup"i', 'Dimas')
        ->click('button:has-text("Pay now")')->click('Exact')->click('button:has-text("Pay Rp")')
        ->assertSee('Try again, or print from the receipt page.')
        ->click('Print receipt')->assertSee('T-001 · Dimas')->assertSee('Direct printing failed');
    $page->script('new Promise((r) => setTimeout(r, 1000))');

    expect($page->script('window.printed'))->toBe(1);
});

it('prints a bundle once with its items as names, and the part a guest paid on a split bill', function () {
    $this->seed(DemoSeeder::class);
    openShift($user = actingAsDemo('tazrin'));
    $bundle = Bundle::create(['name' => 'Pizza Set', 'price' => 70001, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    foreach (['Margherita Pizza' => 1, 'French Fries' => 2] as $name => $qty) {
        $bundle->items()->create(['menu_item_id' => MenuItem::firstWhere('name', $name)->id, 'qty' => $qty]);
    }
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Rina', 'bundles' => [['bundle_id' => $bundle->id, 'qty' => 2, 'picks' => ['choices' => $bundle->items()->pluck('id')->mapWithKeys(fn ($id) => [$id => []])->all()]]]], $user, (string) Str::uuid());
    [$a, $b] = $order->lines->all();
    // Guest 1 takes one whole set of the two: a pizza and both units of one fries line.
    $payment = PaymentService::pay($order->bill, [$a->id, $b->id], [], null, 500_000, (string) Str::uuid(), $user, ['guest' => 1, 'parts' => 2, 'units' => [$a->id => 1, $b->id => 2]]);

    $page = visit("/payments/{$payment->id}/receipt")->resize(1440, 960);
    $page->script(QZ_ON);
    $page->script(FAKE_QZ);
    $page->assertSee('1 x 70.001')->click('button:has-text("Print")');
    $page->script('new Promise((r) => setTimeout(r, 1500))');

    $text = $page->script('window.qzJobs')[0]['text'];
    expect($text)->toContain("Pizza Set\n\x1BE\x00\x1D!\x001 x 70.001".str_repeat(' ', 48 - 10 - 6)."70.001\n  2 x French Fries\n  1 x Margherita Pizza\n");

    // The order still counts two sets, although the split cut every line in two.
    $page->navigate('/orders')->click("[aria-label=\"Open order {$order->number}\"]")->assertSeeIn('[role=dialog] ul', 'Rp 140.002');
    expect($page->script("document.querySelector('[role=dialog] ul li').textContent"))->toBe('2xPizza SetRp 140.002');
});

it('keeps a split guest\'s name readable on the 58 mm printer: accents lose their mark, an all-emoji name falls back to Guest', function (string $name, string $label) {
    $this->seed(DemoSeeder::class);
    Setting::put('paper_width', 58);
    openShift($user = actingAsDemo('tazrin'));
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Agus',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1]]], $user, (string) Str::uuid());
    $payment = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 500_000, (string) Str::uuid(), $user, ['guest' => 1, 'parts' => 2, 'name' => $name]);
    $page = visit("/payments/{$payment->id}/receipt")->resize(1440, 960);
    $page->script(QZ_ON);
    $page->script(FAKE_QZ);
    $page->assertSee('PAID')->click('button:has-text("Print")');
    $page->script('new Promise((r) => setTimeout(r, 1500))');

    $text = $page->script('window.qzJobs')[0]['text'];
    preg_match('/\nTable(.*?)\n-{32}\n/s', $text, $m);
    expect(preg_replace('/\s+/', ' ', trim($m[1])))->toBe($label)
        ->and(max(array_map('strlen', explode("\n", trim($m[0], "\n")))))->toBeLessThanOrEqual(32);
})->with([['Ñoño 🍜 Hamdi', 'T3 - Nono Hamdi (1/2) - bill Agus'], ['🍜🍜', 'T3 - Guest (1/2) - bill Agus']]);

it('opens the cash drawer with a cash dine-in receipt, never with a QRIS one', function (string $method) {
    $this->seed(DemoSeeder::class);
    Setting::put('qris_image_path', 'qris/test.png');
    Illuminate\Support\Facades\DB::table('payment_methods')->where('name', 'QRIS')->update(['is_active' => true]);
    openShift($user = actingAsDemo('tazrin'));
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1]]], $user, (string) Str::uuid());
    $page = visit('/pos')->resize(1280, 800);
    $page->script(QZ_ON); // drawer and auto print are on by default
    $page->script(FAKE_QZ);

    $page->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment');
    $method === 'qris'
        ? $page->click('internal:role=radio[name="QRIS"i]')->click('button:has-text("Payment received")')
        : $page->click('Exact')->click('button:has-text("Pay Rp")');
    $page->assertSee('Back to POS'); // the receipt page prints itself (?print=auto)
    $page->script('new Promise((r) => setTimeout(r, 1500))');

    $text = $page->script('window.qzJobs')[0]['text'];
    expect($text)->toContain('PAID')->and(str_starts_with($text, "\x1Bp\x00\x19\x78"))->toBe($method === 'cash');
})->with(['cash', 'qris']);

const KITCHEN_ON = "localStorage.setItem('maple.printer', JSON.stringify({ connection: 'qz', printer: 'iWare XS-80', kitchenTicket: true }))";

it('prints the receipt with the checks: no tax line, Wi-Fi, and the feedback link as the printer QR, all below 0x80', function () {
    $this->seed(DemoSeeder::class);
    $user = actingAsDemo('tazrin');
    openShift($user);
    foreach (['receipt_tax' => false, 'receipt_wifi' => true, 'receipt_qr' => true, 'receipt_cashier' => false, 'receipt_table' => false] as $k => $v) {
        Setting::put($k, $v);
    }
    Setting::put('wifi_name', 'Maple Guest');
    Setting::put('wifi_password', 'welcome123');
    $order = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Dimas', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'Cheese Burger')->id, 'qty' => 1, 'choice_ids' => []]]], $user, (string) Str::uuid());
    $payment = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 100_000, (string) Str::uuid(), $user);
    $link = BillFeedback::forBill($order->bill->fresh())->url();

    $page = visit("/payments/{$payment->id}/receipt")->resize(1440, 960);
    $page->script(QZ_ON);
    $page->script(FAKE_QZ);
    $page->assertSee('TOTAL (incl. tax)')->assertSee('Wi-Fi: Maple Guest')->assertSee('Password: welcome123')->assertSee('Scan to rate your food')->assertDontSee('Cashier')
        ->click('button:has-text("Print")');
    $page->script('new Promise((r) => setTimeout(r, 1500))');

    $text = $page->script('window.qzJobs')[0]['text'];
    $stored = "\x1D(k".chr(strlen($link) + 3)."\x00"."1P0{$link}";
    expect($text)->toContain('TOTAL (incl. tax)')->toContain("Wi-Fi: Maple Guest\nPassword: welcome123\n")->toContain("\x1D(k\x04\x001A2\x00")->toContain($stored)->toContain("\x1D(k\x03\x001Q0")
        ->not->toContain('Tax 10%')->not->toContain('Cashier')->not->toContain('Takeaway T-001 - Dimas')
        ->and(preg_match('/[^\x00-\x7f]/', $text))->toBe(0); // UTF-8 leaves every byte as it is
});

it('prints a kitchen ticket when this device sends a dine-in order, accepts a QR order or pays a takeaway, once each, never for a device that has it off', function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    $user = actingAsDemo('tazrin');
    openShift($user);
    $page = visit('/pos')->resize(1440, 900);
    $page->script(KITCHEN_ON);
    $page->script(FAKE_QZ);
    $burger = MenuItem::firstWhere('name', 'Cheese Burger');
    $jobs = fn () => $page->script('window.qzJobs');

    // Dine in at the cashier.
    $page->click('[aria-label="Add Cheese Burger"]')->click('[role=dialog] button:has-text("Add ·")')->click('[aria-label="Table"]')->click('internal:role=option[name="T5 · Main hall"s]')->fill('internal:label="Guest name"i', 'Rina')->click('Send to kitchen')->assertSee('Add menu items to start an order.');
    $page->script('new Promise((r) => setTimeout(r, 1000))');
    expect($jobs())->toHaveCount(1);
    $text = $jobs()[0]['text'];
    expect($text)->toContain('ORDER ')->toContain('T5')->toContain('Rina')->toContain("\x1D!\x111x Cheese Burger")->not->toContain('Rp')->not->toContain('35.000')->and(preg_match('/[^\x00-\x7f]/', $text))->toBe(0);

    // A QR order accepted at the cashier, with an option and a note.
    $extra = $burger->optionGroups()->create(['name' => 'Extras', 'min_select' => 0, 'max_select' => 1, 'sort' => 0])->choices()->create(['name' => 'Extra cheese', 'price_delta' => 5000, 'sort' => 0, 'is_active' => true]);
    $burger->update(['allow_notes' => true]);
    $qr = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Andi', 'lines' => [['menu_item_id' => $burger->id, 'qty' => 2, 'choice_ids' => [$extra->id], 'note' => 'No onion']]], null, (string) Str::uuid());
    $page->navigate('/pos?panel=incoming')->assertSee('Andi');
    $page->script(FAKE_QZ); // the same device, a new page
    $page->click('button:has-text("Accept")')->assertSee('No new orders');
    $page->script('new Promise((r) => setTimeout(r, 1000))');
    expect($jobs())->toHaveCount(1); // navigation reset the page's list: only this ticket
    expect($jobs()[0]['text'])->toContain('2x Cheese Burger')->toContain('Extra cheese')->toContain('NOTE: No onion')->toContain($qr->number);

    // Accepted from the notification popup, with the panel closed.
    $page->navigate('/pos')->assertSee('All menu');
    $page->script(FAKE_QZ);
    $popup = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Sari', 'lines' => [['menu_item_id' => $burger->id, 'qty' => 1, 'choice_ids' => []]]], null, (string) Str::uuid());
    $popup->lines()->update(['note' => '辣一点']); // nothing the printer can draw: no bare NOTE: label
    $page->script("window.dispatchEvent(new Event('notifications:poll'))");
    $page->click('[data-test=popup]:has-text("New QR order") button:has-text("Accept")')->assertSee("Order {$popup->number} sent to the kitchen");
    $page->script('new Promise((r) => setTimeout(r, 1000))');
    expect($jobs())->toHaveCount(1)->and($jobs()[0]['text'])->toContain($popup->number)->toContain('Sari')->not->toContain('NOTE:');

    // A takeaway ticket comes with the payment: one receipt and one ticket.
    $page->navigate('/pos');
    $page->script(FAKE_QZ);
    $page->click('internal:role=radio[name="Takeaway"s]')->click('[aria-label="Add Cheese Burger"]')->click('[role=dialog] button:has-text("Add ·")')
        ->fill('internal:label="Name for pickup"i', 'Dimas')->click('button:has-text("Pay now")')->click('Exact')->click('button:has-text("Pay Rp")')->assertSee('Pickup number');
    $page->script('new Promise((r) => setTimeout(r, 1500))');
    $texts = collect($jobs())->pluck('text');
    expect($texts)->toHaveCount(2)->and($texts->filter(fn ($t) => str_contains($t, 'ORDER ') && str_contains($t, 'Takeaway T-001') && str_contains($t, 'Dimas')))->toHaveCount(1)->and($texts->filter(fn ($t) => str_contains($t, 'PAID')))->toHaveCount(1);
});

it('leaves the kitchen ticket off by default and never blocks the order when printing fails', function () {
    $this->seed(DemoSeeder::class);
    openShift(actingAsDemo('tazrin'));
    $page = visit('/pos')->resize(1440, 900);
    $page->script(QZ_ON); // QZ on, kitchen ticket not chosen
    $page->script(FAKE_QZ);
    $page->click('[aria-label="Add Cheese Burger"]')->click('[role=dialog] button:has-text("Add ·")')->click('[aria-label="Table"]')->click('internal:role=option[name="T5 · Main hall"s]')->fill('internal:label="Guest name"i', 'Rina')->click('Send to kitchen')->assertSee('Add menu items to start an order.');
    $page->script('new Promise((r) => setTimeout(r, 1000))');
    expect($page->script('window.qzJobs'))->toBe([]);

    // Option on, QZ Tray not running: a toast, and the order is in the kitchen.
    $page->script(KITCHEN_ON);
    $page->script('window.qzOff = true');
    $page->click('[aria-label="Add French Fries"]')->click('[aria-label="Table"]')->click('internal:role=option[name="T5 ● Rina"s]')->click('Send to kitchen')->assertSee('Kitchen ticket not printed');
    expect(Order::count())->toBe(2);
});

it('shows the kitchen ticket switch in Settings, off, saved on this device only', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('tazrin');
    $page = visit('/settings?section=printer')->resize(1440, 960);
    $page->script(FAKE_QZ);
    $page->assertSee('Print a kitchen ticket when an order is accepted')->assertDontSee('has no switch')
        ->click('#connection')->click('[role=option]:has-text("QZ Tray")')->assertSee('Office Laser · connected')
        ->click('internal:role=switch[name="Print a kitchen ticket when an order is accepted"i]');
    expect($page->script("JSON.parse(localStorage.getItem('maple.printer')).kitchenTicket"))->toBeTrue();
});

it('waits for the feedback QR before the browser prints by itself, never for ever, and not at all without a QR', function () {
    $this->seed(DemoSeeder::class);
    $user = actingAsDemo('tazrin');
    openShift($user);
    Setting::put('receipt_qr', true);
    // Keeps, per print, whether the QR image was there and how long after the visit it came.
    $spy = <<<'JS'
        void (window.prints = [], window.print = () => {
            const img = document.querySelector('article img[alt="QR code"]');
            window.prints.push({ qr: !!img && img.complete && img.naturalWidth > 0, ms: Math.round(performance.now() - window.clicked) });
        })
    JS;
    // Pay a takeaway at the cashier, then its Print receipt link (?print=1) opens the receipt without a page load, so the spy stays.
    $receipt = function (string $setup = 'void 0') use ($spy) {
        $page = visit('/pos')->resize(1024, 768);
        $page->script($spy);
        $page->script($setup);
        $page->click('internal:role=radio[name="Takeaway"s]')->click('[aria-label="Add Cheese Burger"]')->click('[role=dialog] button:has-text("Add ·")')
            ->fill('internal:label="Name for pickup"i', 'Dimas')->click('button:has-text("Pay now")')->click('Exact')->click('button:has-text("Pay Rp")')->assertSee('Pickup number');
        $page->script("document.addEventListener('click', () => { window.clicked = performance.now() }, true)");
        $page->click('Print receipt')->assertSee('Back to POS');
        $page->script('new Promise((r) => setTimeout(r, 3000))');

        return $page->script('window.prints');
    };

    expect($receipt())->toHaveCount(1)->{0}->qr->toBeTrue();
    // The image cannot be made: print without it, at once.
    expect($receipt("void (HTMLCanvasElement.prototype.toDataURL = () => { throw new Error('no canvas') })"))->toHaveCount(1)->{0}->qr->toBeFalse()->{0}->ms->toBeLessThan(1900);
    // It never gets ready: print after about 2 seconds.
    expect($receipt('void (HTMLImageElement.prototype.decode = () => new Promise(() => {}))'))->toHaveCount(1)->{0}->ms->toBeGreaterThan(1900);
    Setting::put('receipt_qr', false);
    expect($receipt('void (HTMLImageElement.prototype.decode = () => new Promise(() => {}))'))->toHaveCount(1)->{0}->ms->toBeLessThan(1900);
});

it('prints a line\'s note under its options through QZ Tray', function () {
    $this->seed(DemoSeeder::class);
    openShift($user = actingAsDemo('tazrin'));
    $burger = MenuItem::firstWhere('name', 'Cheese Burger');
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Rina', 'lines' => [
        ['menu_item_id' => $burger->id, 'qty' => 1, 'choice_ids' => $burger->optionGroups->flatMap->choices->pluck('id')->all(), 'note' => 'no onion'],
        ['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1],
    ]], $user, (string) Str::uuid());
    $order->lines()->whereNull('note')->update(['note' => '🍟🙏']); // the printer has no such characters: no bare label
    $payment = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 200000, (string) Str::uuid(), $user);

    $page = visit("/payments/{$payment->id}/receipt")->resize(1440, 960);
    $page->script(QZ_ON);
    $page->script(FAKE_QZ);
    $page->click('button:has-text("Print")');
    $page->script('new Promise((r) => setTimeout(r, 1500))');

    $text = $page->script('window.qzJobs')[0]['text'];
    expect($text)->toContain("Extra cheese\nNote: no onion\n")->and(substr_count($text, 'Note:'))->toBe(1);
});

it('reprints a split guest\'s receipt through QZ Tray on a tap, even with auto print off', function () {
    $this->seed(DemoSeeder::class);
    openShift($user = actingAsDemo('tazrin'));
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1], ['menu_item_id' => MenuItem::firstWhere('name', 'Garden Salad')->id, 'qty' => 1]]], $user, (string) Str::uuid());
    $page = visit('/pos')->resize(1280, 800);
    $page->script("localStorage.setItem('maple.printer', JSON.stringify({ connection: 'qz', printer: 'iWare XS-80', autoPrint: false, drawer: false }))");
    $page->script(FAKE_QZ);

    $page->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment')
        ->click('internal:role=switch[name="Split bill"i]')
        ->click('internal:role=button[name="Assign French Fries (1 of 1) to Guest 1"s]')->click('internal:role=button[name="Assign Garden Salad (1 of 1) to Guest 2"s]')
        ->click('internal:role=button[name="Pay Guest 1"s]')->click('Exact')->click('button:has-text("Confirm")')
        ->click("button:has-text(\"Print Guest 1's receipt\")");
    $page->script('new Promise((r) => setTimeout(r, 1500))');

    $jobs = $page->script('window.qzJobs');
    expect($jobs)->toHaveCount(1)->and($jobs[0]['text'])->toContain('French Fries')->not->toContain("\x1Bp");
    $page->assertScript("document.querySelectorAll('iframe[data-receipt-frame]').length", 0)->assertNoJavaScriptErrors();
});

it('prints "PPN 11% included" and "PPN on service" through QZ Tray for a payment priced with tax included, rows adding up to the total', function () {
    $this->seed(DemoSeeder::class);
    $user = actingAsDemo('tazrin');
    openShift($user);
    Setting::put('tax_rate', 11);
    Setting::put('tax_included', true);
    Setting::put('service_rate', 5);
    $order = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Dimas', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'Cheese Burger')->id, 'qty' => 1, 'choice_ids' => []]]], $user, (string) Str::uuid());
    $payment = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 100_000, (string) Str::uuid(), $user);
    $onService = $payment->total - $payment->rounding - $payment->subtotal - $payment->service;
    $row = fn (string $label, int $n) => $label.str_repeat(' ', 48 - strlen($label) - strlen($s = number_format($n, 0, ',', '.'))).$s."\n";

    $page = visit("/payments/{$payment->id}/receipt")->resize(1440, 960);
    $page->script(QZ_ON);
    $page->script(FAKE_QZ);
    $page->assertSee('PPN 11% included')->click('button:has-text("Print")');
    $page->script('new Promise((r) => setTimeout(r, 1500))');

    $text = $page->script('window.qzJobs')[0]['text'];
    expect($text)->toContain($row('PPN 11% included', $payment->tax - $onService).$row('PPN on service', $onService))->not->toContain('Tax')->toContain('TOTAL')
        ->and($onService)->toBeGreaterThan(0)
        ->and($payment->subtotal + $payment->service + $onService + $payment->rounding)->toBe($payment->total);
});
