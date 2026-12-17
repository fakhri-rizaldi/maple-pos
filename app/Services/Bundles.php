<?php

namespace App\Services;

use App\Models\Bundle;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Bundles: what is sellable when, and the ordinary order lines a bundle turns into. Prices are always computed here, never read from a request. */
class Bundles
{
    /**
     * Lines for OrderService::place, one per unit inside the bundle, each with qty = bundles ordered, sharing one bundle_group.
     * The shares add up to (price + upcharges + option deltas), so a line total sum × qty is exact.
     *
     * @param  array{groups?: array<int, list<array{option_id: int, choice_ids?: list<int>}>>, choices?: array<int, list<int>>}  $picks  groups: group id → one entry per pick; choices: bundle item id → option choices of that fixed item, an empty list when it has none to choose; every fixed item must be there
     * @return list<array<string, mixed>>
     */
    public static function expand(Bundle $b, array $picks, int $qty): array
    {
        $b->load('items.menuItem.optionGroups.choices', 'groups.options.menuItem.optionGroups.choices');
        $given = $picks['groups'] ?? [];
        $fixed = $picks['choices'] ?? [];
        // Every save gives the parts new ids, so a cart from before a save (new contents, or only a new price) never matches.
        if (array_diff(array_keys($given), $b->groups->modelKeys()) !== [] || array_diff(array_keys($fixed), $b->items->modelKeys()) !== [] || array_diff($b->items->modelKeys(), array_keys($fixed)) !== []) {
            throw ValidationException::withMessages(['bundles' => "{$b->name} has changed"]);
        }
        $units = []; // [item, choice ids, upcharge]
        foreach ($b->items as $bi) {
            for ($n = 0; $n < $bi->qty; $n++) {
                $units[] = [$bi->menuItem, self::ids($fixed[$bi->id]), 0];
            }
        }
        foreach ($b->groups as $group) {
            $entries = $given[$group->id] ?? [];
            if (! is_array($entries) || count($entries) !== $group->pick) {
                throw ValidationException::withMessages(['bundles' => "Pick exactly {$group->pick} for {$group->name} in {$b->name}"]);
            }
            foreach ($entries as $e) {
                $option = $group->options->find(is_array($e) ? ($e['option_id'] ?? null) : null)
                    ?? throw ValidationException::withMessages(['bundles' => "That is not an option of {$group->name} in {$b->name}"]);
                $units[] = [$option->menuItem, self::ids($e['choice_ids'] ?? []), $option->upcharge];
            }
        }

        $deltas = array_map(fn ($u) => (int) $u[0]->optionGroups->flatMap->choices->whereIn('id', $u[1])->sum('price_delta'), $units);
        $normal = array_map(fn ($u, $d) => max(0, $u[0]->price + $d), $units, $deltas);
        $shares = self::shares(max(0, $b->price + array_sum(array_column($units, 2)) + array_sum($deltas)), $normal); // negative deltas never pay the guest
        $group = (string) Str::uuid();

        return array_map(fn ($u, $share) => [
            'menu_item_id' => $u[0]->id, 'qty' => $qty, 'choice_ids' => $u[1], 'unit_price' => $share,
            'bundle_id' => $b->id, 'bundle_name' => $b->name, 'bundle_group' => $group, 'bundle_units' => count($units),
        ], $units, $shares);
    }

    /**
     * Share $total over units in proportion to their normal prices; whole rupiah, largest remainder, the sum is exactly $total.
     * All-zero prices share equally.
     *
     * @param  list<int>  $normalPrices
     * @return list<int>
     */
    public static function shares(int $total, array $normalPrices): array
    {
        $weights = array_sum($normalPrices) > 0 ? $normalPrices : array_fill(0, count($normalPrices), 1);
        $sum = array_sum($weights);
        $shares = array_map(fn ($w) => intdiv($total * $w, $sum), $weights);
        $order = array_keys($weights);
        usort($order, fn ($a, $b) => ($total * $weights[$b]) % $sum <=> ($total * $weights[$a]) % $sum ?: $a <=> $b);
        foreach (array_slice($order, 0, $total - array_sum($shares)) as $i) {
            $shares[$i]++;
        }

        return $shares;
    }

    /** Active, shown on the channel ('pos' or 'qr') and inside its day, date and hours. Hours that run past midnight belong to the day they started. */
    public static function available(Bundle $b, string $channel, ?CarbonImmutable $at = null): bool
    {
        if (! $b->is_active || ! $b->{"show_$channel"}) {
            return false;
        }
        $t = CarbonImmutable::instance($at ?? now())->setTimezone(Setting::get('timezone'));
        $day = $t;
        if ($b->starts_at !== null && $b->ends_at !== null) {
            [$now, $from, $to] = [$t->hour * 60 + $t->minute, self::minutes($b->starts_at), self::minutes($b->ends_at)];
            if ($to > $from ? $now < $from || $now >= $to : $now < $from && $now >= $to) {
                return false;
            }
            if ($to <= $from && $now < $to) {
                $day = $t->subDay();
            }
        }
        $date = $day->toDateString();

        return in_array($day->dayOfWeekIso, $b->days) && (! $b->starts_on || $date >= $b->starts_on) && (! $b->ends_on || $date <= $b->ends_on);
    }

    /** Bundles with a fixed item gone, or a group with no option left. Several picks of one option are allowed, so one option is enough. @return list<int> */
    public static function soldOutIds(): array
    {
        $out = Availability::soldOutItemIds();
        $stock = Ingredient::pluck('stock_qty', 'id');

        return self::load()->filter(fn (Bundle $b) => self::soldOut($b, $out, $stock))->pluck('id')->values()->all();
    }

    /**
     * Everything the POS or QR menu needs, in a fixed number of queries.
     *
     * @return list<array<string, mixed>>
     */
    public static function sellable(string $channel, ?CarbonImmutable $at = null): array
    {
        return self::rows(self::load()->filter(fn (Bundle $b) => self::available($b, $channel, $at)));
    }

    /** All bundles for the Menu List, with whether an order ever used them. @return list<array<string, mixed>> */
    public static function listing(): array
    {
        $used = DB::table('order_lines')->whereNotNull('bundle_id')->distinct()->pluck('bundle_id');

        return array_map(fn (array $b) => $b + ['referenced' => $used->contains($b['id'])], self::rows(self::load()));
    }

    private static function load()
    {
        return Bundle::with('items.menuItem.optionGroups.choices', 'items.menuItem.recipeLines', 'groups.options.menuItem.optionGroups.choices')->orderBy('id')->get();
    }

    private static function rows($bundles): array
    {
        $out = Availability::soldOutItemIds();
        $stock = Ingredient::pluck('stock_qty', 'id');
        $disabled = Availability::disabledChoiceIds();
        $item = fn (MenuItem $i) => ['menu_item_id' => $i->id, 'name' => $i->name, 'price' => $i->price, 'allow_notes' => $i->allow_notes,
            'option_groups' => $i->optionGroups->map(fn ($g) => $g->only('id', 'name', 'min_select', 'max_select') + [
                'choices' => $g->choices->map(fn ($c) => $c->only('id', 'name', 'price_delta') + ['disabled' => in_array($c->id, $disabled, true)])->values(),
            ])->values()];

        return $bundles->map(fn (Bundle $b) => $b->only('id', 'name', 'description', 'price', 'days', 'starts_at', 'ends_at', 'starts_on', 'ends_on', 'show_pos', 'show_qr', 'show_banner', 'is_active') + [
            'photo_url' => $b->photo_path ? Storage::disk('public')->url($b->photo_path) : null,
            'sold_out' => self::soldOut($b, $out, $stock),
            'items' => $b->items->map(fn ($bi) => ['id' => $bi->id, 'qty' => $bi->qty] + $item($bi->menuItem))->values()->all(),
            'groups' => $b->groups->map(fn ($g) => $g->only('id', 'name', 'pick') + ['options' => $g->options->map(fn ($o) => ['id' => $o->id, 'upcharge' => $o->upcharge,
                'sold_out' => self::gone($o->menuItem, $out)] + $item($o->menuItem))->values()->all()])->values()->all(),
        ])->values()->all();
    }

    /** A fixed item is gone, or the stock does not cover all its units together (2 burgers on one bun), or a group has no option left. */
    private static function soldOut(Bundle $b, array $out, $stock): bool
    {
        $needs = [];
        foreach ($b->items as $bi) {
            foreach ($bi->menuItem->recipeLines->groupBy('ingredient_id')->map->sum('base_qty') as $id => $need) { // no ingredientNeeds(): it queries per call
                $needs[$id] = ($needs[$id] ?? 0) + $need * $bi->qty;
            }
        }

        return $b->items->contains(fn ($bi) => self::gone($bi->menuItem, $out))
            || collect($needs)->contains(fn ($need, $id) => $need > ($stock[$id] ?? 0) + 1e-9)
            || $b->groups->contains(fn ($g) => $g->options->reject(fn ($o) => self::gone($o->menuItem, $out))->isEmpty());
    }

    private static function gone(MenuItem $i, array $out): bool
    {
        return $i->archived_at !== null || in_array($i->id, $out, true);
    }

    private static function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    /** @return list<int> */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_map('intval', $ids)));
    }
}
