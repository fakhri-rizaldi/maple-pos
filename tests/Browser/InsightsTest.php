<?php

use App\Models\User;
use App\Services\Insights\Params;
use App\Services\Insights\Run;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => $this->seed(DemoSeeder::class));

it('follows a Refresh to its end without a reload', function () {
    Queue::fake(); // the worker below is the test itself
    actingAsDemo('hendra');
    $page = visit('/reports/insights')->resize(1440, 900)->assertSee('No insights yet')->click('button:has-text("Refresh")')->assertSee('Waiting to start')
        ->assertScript('document.querySelector("button[aria-busy=true]").disabled');

    Run::execute('manual');
    $page->wait(4)->assertSee('Not enough sales history yet')->assertSee('the forecast after 4 more weeks of sales')->assertSee('Insights updated')->assertDontSee('Waiting to start')
        ->assertScript('document.querySelector("button[aria-busy=true]") === null')->assertNoJavaScriptErrors();
});

it('edits the parameters in Settings: errors per field, save, defaults', function () {
    $this->actingAs(User::firstWhere('username', 'hendra'));
    $page = visit('/settings?section=insights')->resize(1440, 960)->assertSee('No key: template texts are used')
        ->fill('internal:label="Cards at most"i', '99')->click('Save changes')->assertSee('must be between 1 and 8');
    expect(Params::current()->get('cards.max'))->toBe(4);

    $page->fill('internal:label="Cards at most"i', '3')->fill('[aria-label="Row 1: last week"]', '2')->click('Save changes')->assertSee('Insights settings saved')->assertDontSee('must be between 1 and 8');
    expect(Params::current()->get('cards.max'))->toBe(3)->and(Params::current()->get('forecast.weight_bands')[1])->toBe([3, 8, 2]);

    $page->click('Reset to defaults')->assertSee('Defaults filled in')->click('Save changes')->wait(1)->assertNoJavaScriptErrors();
    expect(Params::current()->all())->toEqual((new Params)->all());
});
