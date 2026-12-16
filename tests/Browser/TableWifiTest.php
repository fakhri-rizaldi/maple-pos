<?php

use App\Models\ParameterValue;
use App\Models\Setting;
use App\Models\Table;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Pest\Browser\Support\Screenshot;

// The owner adds the Wi-Fi where the design puts "Add Wi-Fi name and password" on Print QR, and the tent carries it.
it('adds the Wi-Fi in the Print QR dialog and prints it on the tent, long names included', function () {
    $this->seed(PermissionSeeder::class);
    ParameterValue::ensure('table_area', 'Main hall');
    Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
    $name = 'The Maple Board Game Cafe Guest5'; // 32 characters, the longest allowed
    $password = str_repeat('Aa1', 21); // 63 characters

    $page = visit('/tables')->resize(1440, 960)
        ->assertSee('Manage areas')
        ->click('button:has-text("Print QR") >> nth=0')
        ->assertDontSee('Wi-Fi password')
        ->click('label:has-text("Add Wi-Fi name and password")')
        ->fill('input[maxlength="32"]', $name)
        ->fill('input[maxlength="63"]', $password)
        ->click('button:has-text("Save Wi-Fi")')
        ->assertSee('Settings saved');
    expect(Setting::get('wifi_name'))->toBe($name)->and(Setting::get('wifi_password'))->toBe($password);
    $page->screenshot(false, 'tables-wifi-dialog')->assertNoJavaScriptErrors();

    $tent = visit('/tables/print?wifi=1&large=1')->resize(900, 1200)->assertSee('Table T4')->assertSee($name)->assertSee($password);
    $tent->screenshot(false, 'tent-wifi-long');
    $tent->assertNoJavaScriptErrors();

    // Without a network the tent is the one it always was.
    Setting::put('wifi_name', '');
    Setting::put('wifi_password', '');
    visit('/tables/print?wifi=1')->resize(900, 1200)->assertSee('Table T4')->assertDontSee('Wi-Fi')->screenshot(false, 'tent-plain');
    expect(Screenshot::path('tent-plain'))->toBeFile();
});
