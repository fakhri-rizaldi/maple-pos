<?php

use Tests\Browser\Support\Fidelity;

$sets = ['button', 'icon-button', 'badge', 'avatar'];

foreach ($sets as $set) {
    it("matches the design: component $set", function () use ($set) {
        Fidelity::assertMatches(visit("/dev/kit?set=$set"), "component-$set");
    });
}
