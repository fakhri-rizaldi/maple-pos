<?php

namespace App\Services\Insights;

use App\Services\BillMath;
use App\Services\SalesFigures;
use App\Services\StockLedger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The summary cards (INSIGHTS-FORMULAS §10): candidates with a score in rupiah a week, of which the best are kept.
 *
 * A card is ['type', 'score', 'confidence', 'payload', 'title', 'body'] and its payload is
 *  - template: the entry in lang/en/insights.php
 *  - facts:    names, days and percentages; the only part that may ever be sent to Gemini as values
 *  - money:    rupiah by placeholder name, never sent as values
 *  - numbers:  other amounts (orders, stock) by placeholder name, never sent as values
 *  - ids:      the menu items or ingredient the card is about
 */
class Cards
{
    /** Scores are per week, so is what they look ahead. */
    private const WEEK = 7;

    /** Longest name in a title, in characters: two of them and the words around fit the column of 255. */
    private const TITLE_NAME = 80;

    /** Movements that carry the average cost of their moment (voids repeat the cost of their sale, receipts carry the purchase price). */
    private const COST_TYPES = ['sale', 'adjustment', 'waste_spoiled'];

    /**
     * @param  array<int, array>  $items  Forecast::items()
     * @return list<array{type: string, score: int, confidence: string, payload: array, title: string, body: string}>
     */
    public static function build(Forecast $f, array $items): array
    {
        $cards = self::opportunities($f);
        if ($f->enough()) {
            $portions = self::portions($f, $items);
            $confidence = $f->confidence();
            $cards = [...$cards, ...self::warnings($f, $items, $portions, $confidence), ...self::risks($f, $items, $portions, $confidence), ...self::infos($f, $confidence)];
        }

        return array_map(fn ($c) => $c + self::text($c['payload']), self::select($cards, $f->p->get('cards.max')));
    }

    /** The best card of every type first, then whatever scores highest. */
    public static function select(array $cards, int $max): array
    {
        usort($cards, fn ($a, $b) => $b['score'] <=> $a['score']); // stable: equal scores keep their order
        $first = $rest = [];
        foreach ($cards as $c) {
            isset($first[$c['type']]) ? $rest[] = $c : $first[$c['type']] = $c;
        }

        return array_slice([...array_values($first), ...$rest], 0, $max);
    }

    /** Title and body from the template; also the fallback for a card Gemini could not write. @return array{title: string, body: string} */
    public static function text(array $payload): array
    {
        $values = $payload['facts'] + self::placeholders($payload);

        $short = array_map(fn ($v) => is_string($v) && Str::length($v) > self::TITLE_NAME ? Str::substr($v, 0, self::TITLE_NAME - 1).'…' : $v, $values);

        return ['title' => __("insights.{$payload['template']}.title", $short), 'body' => __("insights.{$payload['template']}.body", $values)];
    }

    /** The values that stay in Maple, as they are shown: placeholder name => "Rp 35.000" or "1.250,5". @return array<string, string> */
    public static function placeholders(array $payload): array
    {
        return array_map(fn ($v) => 'Rp '.number_format($v, 0, ',', '.'), $payload['money'])
            + array_map(fn ($v) => number_format($v, fmod($v, 1) ? 1 : 0, ',', '.'), $payload['numbers']);
    }

    /** Days until the usage from today on passes the stock, the last day by its share; null when the stock outlasts the forecast. @param  list<float>  $usage  per day, today first */
    public static function daysLeft(float $stock, array $usage): ?float
    {
        $stock = max(0.0, $stock);
        foreach ($usage as $i => $u) {
            if ($u > $stock) {
                return $i + $stock / $u;
            }
            $stock -= $u;
        }

        return null;
    }

    /** Two items often ordered together that no active bundle combines yet. Items sold inside bundles count. */
    private static function opportunities(Forecast $f): array
    {
        $window = $f->p->get('cards.attach_window_days');
        $sold = fn () => Forecast::soldLines($f->today->subDays($window), $f->today->subDay())->distinct()->select('order_lines.order_id', 'order_lines.menu_item_id as id');
        $orders = DB::query()->fromSub($sold(), 's')->groupBy('id')->havingRaw('count(*) >= ?', [$f->p->get('cards.attach_min_orders')])->selectRaw('id, count(*) as n')->pluck('n', 'id');
        if ($orders->isEmpty()) {
            return [];
        }
        $pairs = DB::query()->fromSub($sold()->whereIn('order_lines.menu_item_id', $orders->keys()), 'a')->joinSub($sold(), 'b', fn ($j) => $j->on('a.order_id', '=', 'b.order_id')->on('a.id', '!=', 'b.id'))
            ->groupBy('a.id', 'b.id')->orderBy('a.id')->orderBy('b.id')->selectRaw('a.id as a, b.id as b, count(*) as n')->get();
        $menu = DB::table('menu_items')->whereNull('archived_at')->get(['id', 'name', 'price'])->keyBy('id');
        $bundled = DB::table('bundle_items')->select('bundle_id', 'menu_item_id')
            ->union(DB::table('bundle_options')->join('bundle_groups', 'bundle_groups.id', '=', 'bundle_options.bundle_group_id')->select('bundle_groups.bundle_id', 'bundle_options.menu_item_id'));
        $bundles = DB::table('bundles')->joinSub($bundled, 'i', 'i.bundle_id', '=', 'bundles.id')->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $f->today->toDateString()))->get(['bundles.id', 'i.menu_item_id'])->groupBy('id')->map(fn ($r) => $r->pluck('menu_item_id')->all());

        $weeks = max(1, min($window / 7, $f->weeks)); // a young outlet has not been open for the whole window
        $best = [];
        foreach ($pairs as $p) {
            $attach = $p->n / $orders[$p->a];
            [$a, $b] = [$menu[$p->a] ?? null, $menu[$p->b] ?? null];
            if ($attach < $f->p->get('cards.attach_rate_min') || ! $a || ! $b || $bundles->contains(fn ($ids) => in_array($p->a, $ids) && in_array($p->b, $ids))) {
                continue;
            }
            $card = self::card('opportunity', (1 - $attach) * $orders[$p->a] / $weeks * $b->price * $f->p->get('cards.attach_uplift'), $orders[$p->a] >= 2 * $f->p->get('cards.attach_min_orders') ? 'high' : 'medium', 'opportunity',
                ['menu_a' => $a->name, 'menu_b' => $b->name, 'attach_pct' => (int) round($attach * 100), 'days' => $window],
                ['price_a' => $a->price, 'price_b' => $b->price, 'price_together' => $a->price + $b->price],
                ['orders_a' => $orders[$p->a]], ['menu_a' => $a->id, 'menu_b' => $b->id]);
            // A→B and B→A are one idea: keep the direction worth more.
            $key = min($p->a, $p->b).'-'.max($p->a, $p->b);
            isset($best[$key]) && $best[$key]['score'] >= $card['score'] || $best[$key] = $card;
        }

        return array_values($best);
    }

    /** Ingredients the forecast uses up within stock.danger_days. The score is what cannot be sold in the coming week if nothing is bought. */
    private static function warnings(Forecast $f, array $items, array $portions, string $confidence): array
    {
        // shortcut: the plain recipe only, options such as extra cheese are not in it; add them when their share of the usage matters.
        // Usage as the stock ledger and the restock list take it: the recipe's quantity, not divided by the yield (that is for costs).
        $recipes = DB::table('recipe_lines as r')->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')->join('units as u', 'u.id', '=', 'i.base_unit_id')->leftJoin('suppliers as s', 's.id', '=', 'i.supplier_id')
            ->where('i.is_active', true)->whereIn('r.menu_item_id', array_keys($items))->groupBy('r.menu_item_id', 'i.id', 'u.symbol', 's.lead_time_days')->orderBy('i.id')
            ->selectRaw('r.menu_item_id, i.id, i.name, i.stock_qty, u.symbol, coalesce(i.lead_time_days, s.lead_time_days, 1) as lead, sum(r.base_qty) as need')->get()->groupBy('id');

        $cards = [];
        foreach ($recipes as $lines) {
            $i = $lines[0];
            $usage = $sales = array_fill(0, count(reset($portions)), 0.0);
            foreach ($lines as $l) {
                foreach ($portions[$l->menu_item_id] as $n => $qty) {
                    $usage[$n] += $qty * $l->need;
                    $sales[$n] += $qty * $items[$l->menu_item_id]['price'];
                }
            }
            $left = self::daysLeft((float) $i->stock_qty, $usage);
            if ($left === null || $left > $f->p->get('stock.danger_days')) {
                continue; // an ingredient nobody uses never runs out
            }
            $lost = 0.0;
            $stock = max(0.0, (float) $i->stock_qty);
            for ($n = 0; $n < self::WEEK; $n++) {
                $usage[$n] > $stock && $lost += ($usage[$n] - $stock) / $usage[$n] * $sales[$n];
                $stock = max(0.0, $stock - $usage[$n]);
            }
            $out = $f->today->addDays((int) floor($left));
            $order = $f->today->addDays((int) floor(max(0, $left - $i->lead))); // the same rule as Restock
            $stock = round((float) $i->stock_qty, 1);
            $cards[] = self::card('warning', $lost, $confidence, $stock > 0 ? 'warning' : 'warning_out',
                ['ingredient' => $i->name, 'unit' => $i->symbol, 'when' => $stock > 0 ? self::when($f->today, $out) : 'already used up', 'runs_out_on' => $out->toDateString(), 'days_left' => round($left, 1), 'order_by' => self::when($f->today, $order), 'order_by_date' => $order->toDateString()],
                [], ['daily_usage' => round(array_sum(array_slice($usage, 1, self::WEEK)) / self::WEEK, 1)] + ($stock > 0 ? ['stock' => $stock] : []), ['ingredient' => $i->id]);
        }

        return $cards;
    }

    /** Menu items whose margin fell by cards.margin_drop_pct (relative: 60% to 45% is a drop of 25%). With today's recipe: earlier recipes are not kept. */
    private static function risks(Forecast $f, array $items, array $portions, string $confidence): array
    {
        $days = $f->p->get('cards.margin_compare_days');
        $then = SalesFigures::window($f->today->subDays($days), $f->today)[0];
        $recipes = DB::table('recipe_lines as r')->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')->whereIn('r.menu_item_id', array_keys($items))->where('r.base_qty', '>', 0)
            ->orderBy('r.id')->selectRaw('r.menu_item_id, i.id, i.name, i.avg_cost, r.base_qty / (i.yield_pct / 100.0) as need')->get();
        $costs = self::costsAt($then, $recipes->pluck('id')->unique()->all());
        $prices = self::pricesAt($then, $then->subWeeks($f->p->get('forecast.history_weeks')), array_keys($items));

        $cards = [];
        foreach ($recipes->groupBy('menu_item_id') as $id => $lines) {
            $price = $items[$id]['price'];
            $before = $prices[$id] ?? 0;
            if ($price <= 0 || $before <= 0 || $lines->contains(fn ($l) => ! isset($costs[$l->id]))) {
                continue; // a past price or cost that is not on record is not guessed
            }
            $costNow = $lines->sum(fn ($l) => $l->need * $l->avg_cost);
            $costThen = $lines->sum(fn ($l) => $l->need * $costs[$l->id]);
            // Margins on the prices less any PPN inside them (today's tax setting for both); the card still shows the menu prices.
            [$net, $netBefore] = [BillMath::revenue($price), BillMath::revenue($before)];
            [$now, $was] = [($net - $costNow) / $net, ($netBefore - $costThen) / $netBefore];
            if ($was <= 0 || ($was - $now) / $was * 100 < $f->p->get('cards.margin_drop_pct') - 1e-9) {
                continue;
            }
            $facts = ['menu' => $items[$id]['name'], 'margin_before_pct' => (int) round($was * 100), 'margin_after_pct' => (int) round($now * 100), 'margin_drop_pct' => (int) round(($was - $now) / $was * 100), 'days' => $days];
            $cause = $lines->sortByDesc(fn ($l) => $l->need * ($l->avg_cost - $costs[$l->id]))->first();
            $byCost = $costs[$cause->id] > 0 && $cause->avg_cost > $costs[$cause->id];
            $byCost && $facts += ['cause' => $cause->name, 'cause_pct' => (int) round(($cause->avg_cost / $costs[$cause->id] - 1) * 100)];
            if (! $byCost && $price >= $before) {
                continue; // a cost that went up from 0: there is nothing sound to compare with
            }
            $cards[] = self::card('risk', (($netBefore - $costThen) - ($net - $costNow)) * array_sum(array_slice($portions[$id], 1, self::WEEK)), $items[$id]['new'] ? 'low' : $confidence, $byCost ? 'risk_cost' : 'risk_price', $facts,
                ['price_before' => $before, 'price_after' => $price, 'cost_before' => (int) round($costThen), 'cost_after' => (int) round($costNow)], [], ['menu' => $id]);
        }

        return $cards;
    }

    /** The busiest of the next 7 days, and the last 7 days when they ended far from their forecast. */
    private static function infos(Forecast $f, string $confidence): array
    {
        $cards = [];
        $model = $f->model($f->sales, 'sales:');
        $week = [];
        for ($i = 1; $i <= self::WEEK; $i++) {
            $day = $f->today->addDays($i);
            ($on = Forecast::on($model, $day)) && $week[$day->toDateString()] = $on['value'];
        }
        $top = $week ? max($week) : 0;
        $average = $week ? array_sum($week) / count($week) : 0;
        if ($average > 0 && round(($top / $average - 1) * 100) > 0) {
            $day = CarbonImmutable::parse(array_search($top, $week, true));
            $cards[] = self::card('info', $top - $average, $confidence, 'busiest', ['day' => $day->format('l'), 'date' => $day->toDateString(), 'above_pct' => (int) round(($top / $average - 1) * 100)], ['forecast' => (int) round($top)], [], []);
        }
        $last = $f->lastWeek();
        if ($last && $last['forecast'] > 0 && abs($pct = ($last['actual'] - $last['forecast']) / $last['forecast'] * 100) > $f->p->get('cards.deviation_pct')) {
            $cards[] = self::card('info', abs($last['actual'] - $last['forecast']), $confidence, $pct > 0 ? 'above' : 'below', ['diff_pct' => (int) round(abs($pct))],
                ['actual' => $last['actual'], 'forecast' => (int) round($last['forecast'])], [], []);
        }

        return $cards;
    }

    /** Expected portions per item for today (what is still to come) and every forecast day. @return array<int, list<float>> */
    private static function portions(Forecast $f, array $items): array
    {
        $portions = [];
        foreach ($items as $id => $i) {
            for ($n = 0; $n <= $f->p->get('forecast.horizon_days'); $n++) {
                $portions[$id][] = Forecast::on($i['model'], $f->today->addDays($n))['value'] ?? 0.0;
            }
            // What was sold today has left the stock already.
            $portions[$id][0] = max(0.0, $portions[$id][0] - ($f->portions[$id][$f->today->toDateString()] ?? 0));
        }

        return $portions;
    }

    /**
     * The weighted average cost of ingredients at a past moment: the last movement that recorded it, carried through the receipts after it.
     * Ingredients whose cost cannot be derived are left out.
     *
     * @return array<int, float>
     */
    public static function costsAt(CarbonImmutable $at, array $ids): array
    {
        $anchor = DB::table('stock_movements')->whereIn('type', self::COST_TYPES)->where('created_at', '<', $at)->whereIn('ingredient_id', $ids)
            ->orderBy('ingredient_id')->orderByDesc('created_at')->orderByDesc('id')->selectRaw('distinct on (ingredient_id) ingredient_id, id, created_at, unit_cost');
        $costs = (clone $anchor)->pluck('unit_cost', 'ingredient_id')->map(fn ($v) => (float) $v)->all();
        $receipts = DB::table('stock_movements as m')->leftJoinSub($anchor, 'a', 'a.ingredient_id', '=', 'm.ingredient_id')->where('m.type', 'goods_receipt')->where('m.created_at', '<', $at)->whereIn('m.ingredient_id', $ids)
            ->whereRaw('(a.id is null or (m.created_at, m.id) > (a.created_at, a.id))')->orderBy('m.created_at')->orderBy('m.id')->get(['m.ingredient_id', 'm.qty_change', 'm.balance_after', 'm.unit_cost']);
        foreach ($receipts as $r) {
            $stock = $r->balance_after - $r->qty_change;
            if ($stock <= 0 || isset($costs[$r->ingredient_id])) {
                $costs[$r->ingredient_id] = StockLedger::averageAfter($stock, $costs[$r->ingredient_id] ?? 0.0, (int) round($r->unit_cost * $r->qty_change), (float) $r->qty_change);
            }
        }

        return $costs;
    }

    /** Menu prices at a past moment, read from the last line sold before it (its price without options; bundle lines carry a share). @return array<int, int> */
    private static function pricesAt(CarbonImmutable $at, CarbonImmutable $since, array $ids): array
    {
        return DB::table('order_lines')->where('created_at', '>=', $since)->where('created_at', '<', $at)->whereNull('bundle_id')->whereIn('menu_item_id', $ids)
            ->orderBy('menu_item_id')->orderByDesc('created_at')->orderByDesc('id')->selectRaw('distinct on (menu_item_id) menu_item_id, unit_price, options')->get()
            ->mapWithKeys(fn ($l) => [$l->menu_item_id => $l->unit_price - array_sum(array_column(json_decode($l->options, true), 'delta'))])->all();
    }

    /** "today", "tomorrow" or "on Fri 18 Dec". */
    private static function when(CarbonImmutable $today, CarbonImmutable $day): string
    {
        return match ((int) $today->diffInDays($day)) {
            0 => 'today',
            1 => 'tomorrow',
            default => 'on '.$day->format('D j M'),
        };
    }

    private static function card(string $type, float $score, string $confidence, string $template, array $facts, array $money, array $numbers, array $ids): array
    {
        return ['type' => $type, 'score' => (int) round($score), 'confidence' => $confidence, 'payload' => ['template' => $template, 'facts' => $facts, 'money' => $money, 'numbers' => $numbers, 'ids' => $ids]];
    }
}
