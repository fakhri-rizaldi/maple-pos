<?php

namespace App\Services;

use App\Models\Ingredient;
use App\Models\Opname;
use App\Models\ParameterValue;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock Opname lifecycle: counting -> submitted -> posted (or cancelled).
 * Every transition re-reads the opname row under lock, so a stale or concurrent request cannot post twice.
 */
class OpnameService
{
    /** @param list<int> $ingredientIds */
    public static function start(User $user, string $title, string $scope, array $ingredientIds): Opname
    {
        return DB::transaction(function () use ($user, $title, $scope, $ingredientIds) {
            // Ordered row locks: concurrent starts (and receipts, sales) queue instead of deadlocking, and the overlap check below sees the winner.
            $ingredients = Ingredient::whereIn('id', $ingredientIds)->where('is_active', true)->orderBy('id')->lockForUpdate()->get();
            if ($ingredients->isEmpty()) {
                throw ValidationException::withMessages(['ingredient_ids' => 'Pick at least one active ingredient.']);
            }
            $taken = DB::table('opname_lines as l')->join('opnames as o', 'o.id', '=', 'l.opname_id')
                ->whereIn('o.status', Opname::OPEN)->whereIn('l.ingredient_id', $ingredients->modelKeys())
                ->orderBy('l.ingredient_id')->get(['l.ingredient_id', 'o.number']);
            if ($taken->isNotEmpty()) {
                $names = $ingredients->whereIn('id', $taken->pluck('ingredient_id'))->pluck('name')->take(3)->implode(', ');
                throw ValidationException::withMessages(['ingredient_ids' => "$names is already in count {$taken->first()->number}. Post or cancel it first."]);
            }

            $opname = Opname::create(['number' => sprintf('SO-%04d', Numbers::next('opname', '2000-01-01')), 'title' => $title, 'scope' => $scope, 'user_id' => $user->id]);
            $mark = StockMovement::whereIn('ingredient_id', $ingredients->modelKeys())->groupBy('ingredient_id')->selectRaw('ingredient_id, max(id) as last')->pluck('last', 'ingredient_id');
            foreach ($ingredients as $i) {
                $opname->lines()->forceCreate(['ingredient_id' => $i->id, 'snapshot_qty' => $i->stock_qty, 'snapshot_movement_id' => (int) ($mark[$i->id] ?? 0)]);
            }
            Audit::log('opname.started', $opname, ['number' => $opname->number, 'lines' => $ingredients->count()]);

            return $opname;
        });
    }

    /** The count in progress (counting or waiting for approval), if any. */
    public static function open(): ?Opname
    {
        return Opname::whereIn('status', Opname::OPEN)->latest('id')->first();
    }

    /**
     * Counted quantities, notes and difference reasons. $submit also moves the count to review; a line not changed by the counter (null) is taken as the system quantity.
     *
     * @param  array<int, array{counted_qty: mixed, note: ?string, reason?: ?string}>  $lines  by line id
     */
    public static function saveCount(Opname $opname, array $lines, bool $submit): void
    {
        DB::transaction(function () use ($opname, $lines, $submit) {
            $o = self::lock($opname, ['counting']);
            $own = $o->lines()->get()->keyBy('id');
            foreach ($lines as $id => $data) {
                abort_unless($own->has($id), 422, 'Unknown line.');
                $own[$id]->forceFill(['counted_qty' => $data['counted_qty'] === null || $data['counted_qty'] === '' ? null : round((float) $data['counted_qty'], 3), 'note' => $data['note'] ?? null, 'reason' => array_key_exists('reason', $data) ? $data['reason'] : $own[$id]->reason])->save();
            }
            if ($submit) {
                // Movements after this point are not part of the count: lock the ingredients and note the last ledger movement each one has now.
                $ids = $own->pluck('ingredient_id')->sort()->values();
                Ingredient::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
                $mark = StockMovement::whereIn('ingredient_id', $ids)->groupBy('ingredient_id')->selectRaw('ingredient_id, max(id) as last')->pluck('last', 'ingredient_id');
                foreach ($own as $line) {
                    $line->forceFill(['submit_movement_id' => (int) ($mark[$line->ingredient_id] ?? 0)])->save();
                }
                $expected = self::expected($o); // bounded by the marks just saved
                foreach ($own->whereNull('counted_qty') as $line) {
                    $line->forceFill(['counted_qty' => $expected[$line->id], 'left_empty' => true])->save();
                }
                $o->forceFill(['status' => 'submitted', 'submitted_at' => now()])->save();
                Audit::log('opname.submitted', $o, ['number' => $o->number]);
                Notify::safely(fn () => Notify::event('opname_waiting', ['title' => "Stock opname waiting · {$o->number}", 'detail' => "{$o->title} · {$own->count()} items counted by ".($o->user?->name ?? 'staff'),
                    'subject' => "opname:{$o->id}", 'action' => ['label' => 'Review', 'url' => "/stock-opname/{$o->id}"]], "opname:{$o->id}:{$o->submitted_at->timestamp}"));
            }
            // A reason explains a difference: a line that matches the system (or is not counted) has none.
            $expected = self::expected($o);
            foreach ($own->whereNotNull('reason') as $line) {
                if ($line->counted_qty === null || round($line->counted_qty - $expected[$line->id], 3) == 0) {
                    $line->forceFill(['reason' => null])->save();
                }
            }
        });
    }

    /** Sends a submitted count back to the counter (Recount items); typed values stay, lines that were left empty are empty again. */
    public static function reject(Opname $opname): void
    {
        DB::transaction(function () use ($opname) {
            $o = self::lock($opname, ['submitted']);
            $o->forceFill(['status' => 'counting', 'submitted_at' => null])->save();
            $o->lines()->where('left_empty', true)->update(['counted_qty' => null, 'left_empty' => false]);
            $o->lines()->update(['submit_movement_id' => null]); // System is live again while recounting
            Audit::log('opname.rejected', $o, ['number' => $o->number]);
            Notify::done("opname:{$o->id}");
        });
    }

    public static function cancel(Opname $opname): void
    {
        DB::transaction(function () use ($opname) {
            $o = self::lock($opname, Opname::OPEN);
            $o->forceFill(['status' => 'cancelled'])->save();
            Audit::log('opname.cancelled', $o, ['number' => $o->number]);
            Notify::done("opname:{$o->id}");
        });
    }

    /**
     * Posts the count: one "Opname adjustment" per line that differs, equal to its recorded difference (counted minus expected at submit).
     * Average cost is not touched; the adjustment is valued at the current average cost. Returns false when it was already posted.
     *
     * @param  array<int, string>  $reasons  Parameters "opname reasons" by line id; a line may keep a reason saved earlier
     */
    public static function approve(Opname $opname, User $approver, array $reasons): bool
    {
        return DB::transaction(function () use ($opname, $approver, $reasons) {
            $o = Opname::lockForUpdate()->findOrFail($opname->id);
            if ($o->status === 'posted') {
                return false; // a repeat or a concurrent approve that lost the race: nothing to write
            }
            $o = self::lock($o, ['submitted']);
            $lines = $o->lines()->orderBy('ingredient_id')->get();
            $stock = Ingredient::whereIn('id', $lines->pluck('ingredient_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $expected = self::expected($o);

            $errors = [];
            foreach ($lines as $line) {
                $diff = round($line->counted_qty - $expected[$line->id], 3);
                $reason = $reasons[$line->id] ?? $line->reason;
                if ($diff != 0 && ($reason === null || $reason === '')) {
                    $errors["reasons.{$line->id}"] = 'Pick a reason for this difference.';
                } elseif ($diff != 0 && $reason !== $line->reason && ! ParameterValue::where(['group' => 'opname_reason', 'name' => $reason, 'is_active' => true])->exists()) {
                    $errors["reasons.{$line->id}"] = 'Pick a value from Parameters.';
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($lines as $line) {
                $ingredient = $stock[$line->ingredient_id];
                $diff = round($line->counted_qty - $expected[$line->id], 3);
                $reason = $diff != 0 ? ($reasons[$line->id] ?? $line->reason) : null;
                $line->forceFill(['expected_qty' => $expected[$line->id], 'difference' => $diff, 'unit_cost' => $ingredient->avg_cost, 'reason' => $reason])->save();
                // The recorded difference is posted as a delta on the current stock, so sales after submit are kept.
                if ($diff != 0) {
                    StockLedger::move($ingredient, $diff, 'adjustment', $o, trim("{$o->number} · {$reason}", ' ·'));
                }
            }
            $o->forceFill(['status' => 'posted', 'posted_at' => now(), 'approved_by' => $approver->id])->save();
            Audit::log('opname.posted', $o, ['number' => $o->number, 'lines' => $lines->count()]);
            Notify::done("opname:{$o->id}");

            return true;
        });
    }

    /** What the system says each line held when the count was submitted: the snapshot plus the ledger movements between the start and the submit (sales, waste, receipts). By line id. */
    public static function expected(Opname $opname): array
    {
        return DB::table('opname_lines as l')
            ->leftJoin('stock_movements as m', fn ($j) => $j->on('m.ingredient_id', '=', 'l.ingredient_id')->whereColumn('m.id', '>', 'l.snapshot_movement_id')->where(fn ($q) => $q->whereNull('l.submit_movement_id')->orWhereColumn('m.id', '<=', 'l.submit_movement_id')))
            ->where('l.opname_id', $opname->id)->groupBy('l.id', 'l.snapshot_qty')
            ->selectRaw('l.id, l.snapshot_qty + coalesce(sum(m.qty_change), 0) as expected')
            ->pluck('expected', 'id')->map(fn ($v) => round((float) $v, 3))->all();
    }

    private static function lock(Opname $opname, array $allowed): Opname
    {
        $o = Opname::lockForUpdate()->findOrFail($opname->id);
        if (! in_array($o->status, $allowed, true)) {
            throw ValidationException::withMessages(['opname' => "This count is {$o->status} and cannot be changed that way."]);
        }

        return $o;
    }
}
