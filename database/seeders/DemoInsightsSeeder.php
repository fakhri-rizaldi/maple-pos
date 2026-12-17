<?php

namespace Database\Seeders;

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\InsightRun;
use App\Models\MenuItem;
use App\Models\Setting;
use App\Models\User;
use App\Services\BusinessDay;
use App\Services\Insights\Cards;
use App\Services\Insights\Forecast;
use App\Services\Insights\Params;
use App\Services\Insights\Run;
use App\Services\Notify;
use App\Services\StockLedger;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A demo in which every card of Insights has a reason to show. Only the data is staged; the cards come out of the real calculation:
 * two items that sell together (Opportunity), an ingredient nearly gone (Warning), a dearer purchase (Risk) and a busy weekend (Info).
 * Runs dated on the past Mondays give the accuracy and "actual vs forecast" something to compare with.
 * Run via `php artisan maple:demo-insights`. Replaces the sales made by maple:demo-history and maple:demo-today; other sales stay.
 */
class DemoInsightsSeeder
{
    /** Twelve full weeks: less keeps the confidence low. */
    public const DAYS = 85;

    /** Average costs before this demo raised one, so running it again starts from the real ones. */
    private const COSTS = 'demo_insights_costs';

    public function __construct(private DemoHistorySeeder $history) {}

    /** @return array<string, string> card type => title */
    public function run(?string $until, Closure $say, int $days = self::DAYS): array
    {
        [$a, $b] = $this->pair();
        $say("Pair: {$a->name} + {$b->name}");
        foreach (Setting::get(self::COSTS) ?? [] as $id => $cost) {
            Ingredient::whereKey($id)->update(['avg_cost' => $cost]);
        }

        $say('Deleting the earlier demo sales...');
        $this->history->fresh();
        InsightRun::query()->delete(); // forecasts of the deleted sales
        $this->history->pair = [$a->id, $b->id];
        $this->history->run($days, fn (int $left) => $left % 7 === 0 && $say("Sales: {$left} days to go..."));

        return Notify::muted(function () use ($a, $until, $say) {
            $say('Forecasts of the past weeks...');
            $this->pastRuns();
            $say("Today's sales...");
            $this->history->today($until);
            $dear = $this->raiseCost($a);
            $this->runLow($a, $dear);
            $say('Insights of today...');
            $run = Run::execute('manual');
            if ($run?->status !== 'success') {
                throw new \RuntimeException('The Insights run failed: '.($run->error ?? 'another run is going on').'.');
            }

            return $run->cards->pluck('title', 'type')->all() + ['text' => $run->text_source];
        });
    }

    /** A dish with a recipe of at least two ingredients, and the cheapest item of another category that no active bundle joins to it. */
    private function pair(): array
    {
        $items = $this->history->items()->load('recipeLines');
        $bundled = DB::table('bundle_items')->select('bundle_id', 'menu_item_id')
            ->union(DB::table('bundle_options')->join('bundle_groups', 'bundle_groups.id', '=', 'bundle_options.bundle_group_id')->select('bundle_groups.bundle_id', 'bundle_options.menu_item_id'))
            ->get()->groupBy('bundle_id')->map(fn ($r) => $r->pluck('menu_item_id')->all());
        foreach ($items->filter(fn (MenuItem $i) => $i->recipeLines->unique('ingredient_id')->count() >= 2)->sortByDesc(fn (MenuItem $i) => $i->recipeLines->count()) as $a) {
            $b = $items->where('menu_category_id', '!=', $a->menu_category_id)->sortBy('price')
                ->first(fn (MenuItem $i) => ! $bundled->contains(fn ($ids) => in_array($a->id, $ids) && in_array($i->id, $ids)));
            if ($b) {
                return [$a, $b];
            }
        }

        throw new \RuntimeException('Needs a menu item whose recipe has two ingredients or more, and an item of another category not bundled with it.');
    }

    /** The weekly runs of the last eight Mondays, as they would have been made then; template texts, so Gemini is not asked. */
    private function pastRuns(): void
    {
        $key = config('services.gemini.key');
        $monday = BusinessDay::date()->startOfWeek();
        config(['services.gemini.key' => null]);
        try {
            for ($w = 8; $w >= 0; $w--) {
                $this->clock($monday->subWeeks($w)->setTime(5, 0));
                Run::execute('weekly');
            }
        } finally {
            $this->clock(null);
            config(['services.gemini.key' => $key]);
        }
    }

    private function clock(?CarbonImmutable $at): void
    {
        Carbon::setTestNow($at);
        CarbonImmutable::setTestNow($at);
    }

    /** Buys the dish's costliest ingredient at a price that takes a quarter off the dish's margin. */
    private function raiseCost(MenuItem $dish): Ingredient
    {
        return DB::transaction(function () use ($dish) {
            $need = $dish->recipeLines->groupBy('ingredient_id')->map(fn ($l) => $l->sum('base_qty'));
            $rows = Ingredient::with('purchaseUnits')->whereKey($need->keys())->lockForUpdate()->get();
            $cost = $rows->sum(fn (Ingredient $i) => $need[$i->id] * $i->recipeCostPerBase());
            $i = $rows->sortByDesc(fn (Ingredient $i) => $need[$i->id] * $i->recipeCostPerBase())->first();
            Setting::put(self::COSTS, [$i->id => $i->avg_cost]);

            $drop = (Params::current()->get('cards.margin_drop_pct') + 5) / 100;
            $target = $i->avg_cost + $drop * ($dish->price - $cost) / $need[$i->id] * $i->yield_pct / 100;
            $unit = $i->purchaseUnits->first();
            $packs = max(1, (int) ceil(max($i->stock_qty, 1) / $unit->contains_qty)); // about as much again as there is
            $qty = $packs * $unit->contains_qty;
            $price = (int) ceil(($target * (max(0, $i->stock_qty) + $qty) - max(0, $i->stock_qty) * $i->avg_cost) / $qty * $unit->contains_qty);
            $gr = GoodsReceipt::create(['number' => 'GRD-PRICE-'.BusinessDay::date()->format('Ymd'), 'supplier_id' => $i->supplier_id, 'received_on' => BusinessDay::date()->toDateString(), 'user_id' => User::role('Owner')->orderBy('id')->value('id')]);
            $gr->lines()->create(['ingredient_id' => $i->id, 'purchase_unit_id' => $unit->id, 'qty' => $packs, 'price' => $price, 'line_total' => $packs * $price, 'base_qty' => $qty]);
            $gr->forceFill(['total' => $packs * $price])->save();
            StockLedger::receive($gr);

            return $i;
        });
    }

    /** Counts another ingredient of the dish down until the forecast says it runs out within the limit; the dish itself stays on sale. */
    private function runLow(MenuItem $dish, Ingredient $not): void
    {
        Auth::setUser(User::role('Owner')->orderBy('id')->first());
        $line = $dish->recipeLines->where('ingredient_id', '!=', $not->id)->sortByDesc('base_qty')->first();
        $daily = (float) DB::table('stock_movements')->where('ingredient_id', $line->ingredient_id)->where('type', 'sale')->where('created_at', '>=', now()->subDays(14))->sum('qty_change') / -14;
        foreach ([1.5, 1.2, 1.0, 0.8, 0.6] as $days) {
            DB::transaction(function () use ($line, $daily, $days) {
                $i = Ingredient::findOrFail($line->ingredient_id);
                StockLedger::move($i, max($line->base_qty * 3, round($daily * $days)) - $i->stock_qty, 'adjustment', note: 'Demo: nearly used up');
            });
            $forecast = new Forecast(Params::current(), BusinessDay::date());
            if (collect(Cards::build($forecast, $forecast->items()))->contains('type', 'warning')) {
                break;
            }
        }
        Auth::logout();
    }
}
