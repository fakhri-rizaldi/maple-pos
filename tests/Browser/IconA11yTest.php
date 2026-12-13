<?php

use Database\Seeders\DemoSeeder;

beforeEach(fn () => $this->seed(DemoSeeder::class));

// Visible buttons/links with no text, aria-label, aria-labelledby or title: a screen reader announces nothing.
const UNNAMED_CONTROLS = <<<'JS'
(() => [...document.querySelectorAll('button, a[href], [role=button]')]
    .filter((el) => el.getBoundingClientRect().width > 0 && !el.closest('[aria-hidden=true]'))
    .filter((el) => !el.textContent.trim() && !['aria-label', 'aria-labelledby', 'title'].some((a) => el.getAttribute(a)))
    .map((el) => el.outerHTML.slice(0, 120))
    .join(' | '))()
JS;

it('gives every icon-only control an accessible name on every staff screen', function (string $path) {
    actingAsDemo('hendra');

    $page = visit($path)->resize(1440, 960)->assertNoJavaScriptErrors();

    expect($page->script(UNNAMED_CONTROLS))->toBe('');
})->with(STAFF_ROUTES);
