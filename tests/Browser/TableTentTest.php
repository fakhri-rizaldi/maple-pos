<?php

use App\Models\ParameterValue;
use App\Models\Table;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

it('downloads one table tent as a PNG sharp enough to print', function () {
    $this->seed(PermissionSeeder::class);
    ParameterValue::ensure('table_area', 'Main hall');
    Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));

    $page = visit('/tables')->resize(1440, 960)->click('[aria-label="Edit T4"]')->assertSee('Table QR code');
    // Keep what the link would download: the file name and the picture.
    $page->script('void (HTMLAnchorElement.prototype.click = function () { window.saved = fetch(this.href).then((r) => r.blob()).then(createImageBitmap).then((b) => ({ name: this.download, w: b.width, h: b.height })) })');
    $page->click('button:has-text("Download PNG")');
    $saved = $page->script('new Promise((r) => setTimeout(() => window.saved.then(r), 500))');

    expect($saved['name'])->toBe('table-T4-qr.png')->and($saved['w'])->toBeGreaterThanOrEqual(1000)->and($saved['h'])->toBeGreaterThan($saved['w']);
    $page->assertNoJavaScriptErrors();
});
