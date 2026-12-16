<?php

use Database\Seeders\DemoSeeder;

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

    $page->click('button:has-text("Takeaway")')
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

    $page->click('button:has-text("Takeaway")')
        ->click('[aria-label="Add Cheese Burger"]')->click('[role=dialog] button:has-text("Add ·")')
        ->fill('internal:label="Name for pickup"i', 'Dimas')
        ->click('button:has-text("Pay now")')->click('Exact')->click('button:has-text("Pay Rp")')
        ->assertSee('Use Print receipt instead')
        ->click('Print receipt')->assertSee('T-001 · Dimas')->assertSee('Direct printing failed');
    $page->script('new Promise((r) => setTimeout(r, 1000))');

    expect($page->script('window.printed'))->toBe(1);
});
