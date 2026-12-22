<?php

namespace App\Services;

use App\Models\Ingredient;
use App\Models\SharedReplacement;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Shared ingredients (frying oil): one replacement = one batch out of stock; its cost is spread over the portions sold until the next one. */
class SharedCosts
{
    public const UNDO_MINUTES = 10;

    private const LIVE = ['pending', 'cooking', 'ready', 'served', 'picked_up'];

    public static function replace(Ingredient $i, User $by): SharedReplacement
    {
        return DB::transaction(function () use ($i, $by) {
            $locked = Ingredient::lockForUpdate()->findOrFail($i->id);
            $locked->shared_batch_qty !== null || throw ValidationException::withMessages(['ingredient' => "{$locked->name} is not a shared ingredient."]);
            $r = SharedReplacement::create(['ingredient_id' => $locked->id, 'batch_qty' => $locked->shared_batch_qty, 'unit_cost' => (int) round($locked->shared_batch_qty * $locked->avg_cost), 'user_id' => $by->id, 'replaced_at' => now()]);
            $m = StockLedger::move($locked, -$locked->shared_batch_qty, 'shared_replace', $r, 'Replaced');
            $r->update(['stock_movement_id' => $m->id]);
            Audit::log('shared.replaced', $r);

            return $r;
        });
    }

    public static function undo(SharedReplacement $r, User $by): void
    {
        $by->can('costs.manage') || ($r->user_id === $by->id && $r->replaced_at->gt(now()->subMinutes(self::UNDO_MINUTES))) || throw new AccessDeniedHttpException('Too late to undo this replacement.');
        DB::transaction(function () use ($r) {
            $row = SharedReplacement::lockForUpdate()->findOrFail($r->id);
            if ($row->undone_at) {
                return;
            }
            StockLedger::move(Ingredient::findOrFail($row->ingredient_id), $row->batch_qty, 'shared_replace', $row, 'Replacement undone', unitCost: $row->unit_cost / $row->batch_qty);
            $row->update(['undone_at' => now()]);
            Audit::log('shared.undone', $row);
        });
    }

    /** The latest live replacement: its cycle is still open, so it has no completed row yet. */
    public static function current(Ingredient $i): ?array
    {
        $r = SharedReplacement::where('ingredient_id', $i->id)->whereNull('undone_at')->with('user:id,name')->orderByDesc('replaced_at')->orderByDesc('id')->first();

        return $r ? ['id' => $r->id, 'from' => $r->replaced_at, 'cost' => $r->unit_cost, 'by' => $r->user->name] : null;
    }

    /** Completed cycles between consecutive live replacements, newest first. $latest limits the work to the newest N replacements. */
    public static function cycles(Ingredient $i, ?int $latest = null): Collection
    {
        $reps = SharedReplacement::where('ingredient_id', $i->id)->whereNull('undone_at')->with('user:id,name')->orderByDesc('replaced_at')->orderByDesc('id')->when($latest, fn ($q) => $q->limit($latest))->get()->reverse()->values();
        $menuIds = $i->sharedMenuItems()->pluck('menu_items.id');
        $rows = $reps->slice(1)->values()->map(function (SharedReplacement $to, $n) use ($reps, $menuIds) {
            $from = $reps[$n];
            $portions = $menuIds->isEmpty() ? 0 : self::portions($menuIds, $from->replaced_at, $to->replaced_at);

            return ['id' => $from->id, 'from' => $from->replaced_at, 'to' => $to->replaced_at, 'cost' => $from->unit_cost, 'portions' => $portions,
                'per_portion' => $portions > 0 ? intdiv($from->unit_cost, $portions) : null, 'by' => $from->user->name, 'early' => false];
        });
        // "early" compares against the mean of the other cycles (needs 2+ cycles); from one sum, so it stays linear.
        $len = fn ($c) => $c['from']->diffInSeconds($c['to'], true);
        $n = $rows->count();
        $sum = $rows->sum($len);
        $rows = $rows->map(fn ($c) => ['early' => $n > 1 && $len($c) < 0.6 * ($sum - $len($c)) / ($n - 1)] + $c);

        return $rows->sortByDesc('from')->values();
    }

    /** Portions of these menu items (null: all menus) on live orders in [from, to): not voided, not refunded; bundle components and split lines count as stored. */
    public static function portions(?iterable $menuIds, $from, $to): int
    {
        return (int) self::soldQuery($menuIds, $from, $to)->sum('l.qty');
    }

    /** The same portions grouped by menu item: [menu_item_id => qty]. */
    public static function portionsByMenu($from, $to): array
    {
        return self::soldQuery(null, $from, $to)->groupBy('l.menu_item_id')->selectRaw('l.menu_item_id, sum(l.qty) as qty')->pluck('qty', 'menu_item_id')->map(fn ($v) => (int) $v)->all();
    }

    private static function soldQuery(?iterable $menuIds, $from, $to)
    {
        return DB::table('order_lines as l')->join('orders as o', 'o.id', '=', 'l.order_id')->leftJoin('payments as p', 'p.id', '=', 'l.payment_id')
            ->when($menuIds !== null, fn ($q) => $q->whereIn('l.menu_item_id', collect($menuIds)))->whereNull('l.voided_at')->whereNull('p.refunded_at')->whereIn('o.status', self::LIVE)
            ->where('o.created_at', '>=', $from)->where('o.created_at', '<', $to);
    }

    /** Average cost per portion over the last three cycles that sold something. */
    public static function perPortion(Ingredient $i): array
    {
        $used = self::cycles($i, 10)->filter(fn ($c) => $c['portions'] > 0)->take(3);

        return ['amount' => $used->isEmpty() ? 0 : (int) round($used->avg('per_portion')), 'cycles' => $used->count()];
    }
}
