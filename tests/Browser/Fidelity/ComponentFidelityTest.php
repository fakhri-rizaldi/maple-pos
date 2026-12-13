<?php

use Tests\Browser\Support\Fidelity;

$sets = ['button', 'icon-button', 'badge', 'avatar', 'checkbox', 'radio', 'switch', 'input', 'textarea', 'select', 'search-bar', 'pin-input', 'quantity-stepper', 'image-upload', 'tabs', 'pagination', 'table-row', 'stat-card', 'card', 'page-header', 'empty-state', 'logo', 'toast', 'dialog', 'nav-item', 'nav-group', 'nav-sub-item'];

foreach ($sets as $set) {
    it("matches the design: component $set", function () use ($set) {
        Fidelity::assertMatches(visit("/dev/kit?set=$set"), "component-$set");
    });
}

it('matches the design: component sidebar (expanded, collapsed, sheet)', function () {
    Fidelity::assertMatches(visit('/dev/kit?set=sidebar'), 'component-sidebar');
});
