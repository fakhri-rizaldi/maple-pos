<?php

use Database\Seeders\DemoSeeder;
use Spatie\Permission\Models\Role;

it('deletes a custom role from User Access, then still saves the other roles', function () {
    $this->seed(DemoSeeder::class);
    Role::create(['name' => 'Shift lead']);
    actingAsDemo('hendra');

    visit('/access')->resize(1366, 768)
        ->assertMissing('[aria-label="Delete Kasir"]')
        ->click('[aria-label="Delete Shift lead"]')->assertSee('Delete Shift lead?')
        ->click('Delete role')->assertSee('Role Shift lead deleted')->assertMissing('[aria-label="Delete Shift lead"]')
        ->click('[aria-label="Kasir: Approve void"]')->assertSee('1 unsaved change')
        ->click('Save changes')->assertSee('Access saved')
        ->assertNoJavaScriptErrors();
});
