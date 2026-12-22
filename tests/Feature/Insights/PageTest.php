<?php

use App\Jobs\RunInsights;
use App\Models\Ingredient;
use App\Models\InsightRun;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Services\Insights\Params;
use App\Services\Insights\Run;
use Carbon\CarbonImmutable;
use Database\Seeders\FidelitySeeder;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

function insightsUser(string ...$permissions): User
{
    test()->seed(PermissionSeeder::class);
    $user = User::factory()->create();
    $permissions && $user->givePermissionTo($permissions);
    test()->actingAs($user);

    return $user;
}

it('opens only with reports.insights, and refreshes only with both permissions', function () {
    Queue::fake();
    $user = insightsUser();
    $this->get('/reports/insights')->assertForbidden();
    $this->post('/reports/insights/refresh')->assertForbidden();

    $user->givePermissionTo('reports.insights');
    $this->get('/reports/insights')->assertOk()->assertInertia(fn ($p) => $p->component('reports/insights')->where('run', null)->where('overview', null)->where('refresh', ['state' => 'idle', 'slow' => false, 'can' => false]));
    $this->post('/reports/insights/refresh')->assertForbidden();
    Queue::assertNothingPushed();
});

it('queues one refresh, says when no worker takes it, and follows the run', function () {
    Queue::fake();
    insightsUser('reports.insights', 'reports.insights_refresh');
    $state = fn (string $state, bool $slow = false) => $this->get('/reports/insights')->assertInertia(fn ($p) => $p->where('refresh.state', $state)->where('refresh.slow', $slow));

    $this->post('/reports/insights/refresh')->assertRedirect();
    $this->post('/reports/insights/refresh')->assertRedirect();
    Queue::assertPushed(RunInsights::class, 1);
    Queue::assertPushed(RunInsights::class, fn ($job) => $job->kind === 'manual');
    $state('queued');
    $this->travel(61)->seconds();
    $state('queued', true);

    // The worker starts it: the row takes over from the queue.
    $id = DB::table('insight_runs')->insertGetId(['kind' => 'manual', 'status' => 'running', 'business_date' => '2026-12-14', 'params' => '{}', 'started_at' => now()]);
    $state('running');
    $this->post('/reports/insights/refresh');
    Queue::assertPushed(RunInsights::class, 1);

    DB::table('insight_runs')->where('id', $id)->update(['status' => 'failed', 'finished_at' => now(), 'error' => 'SQLSTATE secret']);
    $state('failed')->assertDontSee('SQLSTATE secret');
    $this->post('/reports/insights/refresh');
    $state('queued');
});

it('treats a run that was killed as failed, so Refresh works again', function () {
    insightsUser('reports.insights', 'reports.insights_refresh');
    DB::table('insight_runs')->insert(['kind' => 'weekly', 'status' => 'running', 'business_date' => '2026-12-14', 'params' => '{}', 'started_at' => now()->subMinutes(11)]);
    $this->get('/reports/insights')->assertInertia(fn ($p) => $p->where('refresh.state', 'failed'));

    $this->post('/reports/insights/refresh'); // the queue is sync in tests
    $this->get('/reports/insights')->assertInertia(fn ($p) => $p->where('refresh.state', 'idle')->where('run.missing.weeks_needed', 4)->where('run.heatmap.missing.weeks_needed', 1)->where('run.cards', []));
});

it('keeps showing the last good run after a failure, and warns when it is old', function () {
    insightsUser('reports.insights');
    $this->travelTo(CarbonImmutable::parse('2026-12-07 05:00', 'Asia/Jakarta'));
    $good = Run::execute('weekly');
    $this->travelTo(CarbonImmutable::parse('2026-12-14 05:00', 'Asia/Jakarta'));
    pastRun('2026-12-14', [], 'failed');
    $this->get('/reports/insights')->assertInertia(fn ($p) => $p->where('refresh.state', 'failed')->where('run.date', $good->business_date->toDateString())->where('run.at', '2026-12-07 05:00')->where('run.stale', false));

    InsightRun::where('status', 'failed')->delete();
    $this->travelTo(CarbonImmutable::parse('2026-12-15 05:01', 'Asia/Jakarta'));
    $this->get('/reports/insights')->assertInertia(fn ($p) => $p->where('refresh.state', 'idle')->where('run.stale', true));
});

it('sends what the screen shows and links cards only to screens the user may open', function () {
    $this->seed(FidelitySeeder::class);
    FidelitySeeder::state('insights');
    $cards = fn () => collect($this->get('/reports/insights')->assertOk()->inertiaProps('run.cards'));

    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));
    expect($cards()->pluck('action.url')->all())->toBe(['/menu?view=bundles', '/goods-receipts', '/menu', '/reports/attendance']);
    $this->get('/reports/insights')->assertInertia(fn ($p) => $p->where('overview.total.value', 64_500_000)->where('overview.this_week.actual', 26_700_000)->where('overview.busiest.date', '2026-12-12')
        ->has('run.staffing', 4)->where('run.weeks', 12)->where('run.gemini', true)->missing('run.params')->missing('run.error'));

    // Without stock.history and costs.manage the stock and margin cards are left out: their text carries the numbers.
    $this->actingAs(tap(User::factory()->create())->givePermissionTo('reports.insights', 'master.ingredients'));
    expect($cards()->pluck('type')->all())->not->toContain('warning')->not->toContain('risk')->and($cards()->pluck('action.url')->all())->toBe([null, null]);
});

it('saves the parameters per group, with an error on each bad field, for settings.outlet only', function () {
    $user = insightsUser('settings.printer');
    $this->put('/settings/insights', ['cards' => ['max' => 3]])->assertForbidden();
    $this->get('/settings')->assertInertia(fn ($p) => $p->where('insights', null));

    config(['services.gemini.key' => 'very-secret']);
    $user->givePermissionTo('settings.outlet');
    $this->get('/settings')->assertDontSee('very-secret')->assertInertia(fn ($p) => $p->where('insights.gemini_key', true)->where('insights.values.cards.max', 4)
        ->where('insights.fields', fn ($f) => $f['forecast.trend_min'] == ['default' => 0.8, 'min' => 0.5, 'max' => 1] && $f['confidence.medium_max_error_pct'] == ['default' => 20, 'min' => null, 'max' => 100] && $f['schedule.weekly_time'] == ['default' => '05:00', 'min' => null, 'max' => null]));

    $this->put('/settings/insights', ['cards' => ['max' => '99'], 'stock' => ['danger_days' => '']])->assertSessionHasErrors(['cards.max', 'stock.danger_days']);
    $this->put('/settings/insights', ['cards' => ['max' => '3'], 'gemini' => ['enabled' => false]])->assertSessionHasNoErrors();
    expect(Params::current()->get('cards.max'))->toBe(3)->and(Params::current()->get('gemini.enabled'))->toBeFalse();
});

it('tells the Owner when the weekly run is ready, not after a Refresh or without a forecast', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 05:00', 'Asia/Jakarta'));
    $this->seed([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);
    $owner = tap(User::factory()->create())->assignRole('Owner');
    $tea = dish('Tea', [])->id;
    $rows = fn () => DB::table('notifications')->where('event', 'weekly_insights')->where('notifiable_id', $owner->id)->get();

    Run::execute('weekly');
    soldOrder('2026-11-16 12:00', [$tea => 1]);
    Run::execute('manual');
    expect($rows())->toBeEmpty();

    Run::execute('weekly');
    expect(json_decode($rows()->sole()->data, true))->toMatchArray(['title' => 'Weekly insights are ready', 'detail' => "This week's summary · 14 Dec – 20 Dec", 'action' => ['label' => 'Open', 'url' => '/reports/insights']]);
});

it('lists the ingredients that run out first, only for people who may see stock', function () {
    $user = insightsUser('reports.insights', 'stock.history');
    $this->seed(UnitSeeder::class);
    $cheese = Ingredient::create(['name' => 'Cheese', 'base_unit_id' => Unit::where('symbol', 'pcs')->value('id'), 'min_stock' => 0, 'lead_time_days' => 1, 'buy_every_days' => 7]);
    $cheese->forceFill(['stock_qty' => 20])->save();
    $cheese->purchaseUnits()->create(['name' => 'Pack', 'contains_qty' => 10]);
    // 70 used in 14 days = 5 a day; 20 left = 4 days.
    StockMovement::forceCreate(['ingredient_id' => $cheese->id, 'type' => 'sale', 'qty_change' => -70, 'balance_after' => 20, 'unit_cost' => 0, 'created_at' => now()]);

    $this->get('/reports/insights')->assertInertia(fn ($p) => $p->has('ingredients', 1)->where('ingredients.0.name', 'Cheese')->where('ingredients.0.daily_usage', 5)->where('ingredients.0.days_left', 4)->where('can.receive', false));

    $user->revokePermissionTo('stock.history');
    $this->get('/reports/insights')->assertInertia(fn ($p) => $p->where('ingredients', null));
});
