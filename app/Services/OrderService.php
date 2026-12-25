<?php

namespace App\Services;

use App\Events\OrderUpdated;
use App\Models\Bill;
use App\Models\Bundle;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Every order status change and every stock movement for orders goes through here. */
class OrderService
{
    public const SPLIT_REFUSAL = "This table's bill is being split. Finish the split first.";

    private const NEXT = ['pending' => 'cooking', 'cooking' => 'ready'];

    /** The kitchen has started: from here on the ingredients are used and nothing is voided. */
    private const IN_KITCHEN = ['cooking', 'ready', 'served', 'picked_up'];

    /** Prefix of void_reason (and of the waste note) for a line written off by wasteMistake(). */
    public const MISTAKE = 'Restaurant mistake · ';

    /** @param array{type: string, table_id?: int, guest_name: string, guest_phone?: string, lines: list<array{menu_item_id: int, qty: int, choice_ids?: list<int>, note?: string}>, bundles?: list<array{bundle_id: int, qty: int, picks: array, note?: string}>} $data */
    public static function place(array $data, ?User $by, string $idempotencyKey): Order
    {
        if ($existing = Order::firstWhere('idempotency_key', $idempotencyKey)) {
            return self::sameRequest($existing, $data, $by);
        }

        $data = Validator::make($data, [
            'type' => ['required', Rule::in(['dine_in', 'takeaway'])],
            'table_id' => ['required_if:type,dine_in', 'prohibited_if:type,takeaway', 'nullable', 'integer'],
            // A held cashier takeaway takes more orders by its bill; dine-in joins its bill through the table.
            'bill_id' => ['nullable', 'integer', 'prohibited_if:type,dine_in'],
            'guest_name' => ['required', 'string', 'max:100'],
            'guest_phone' => ['nullable', 'string', 'max:30'],
            'hold' => ['boolean'],
            'device_id' => ['nullable', 'string', 'max:64'],
            'lines' => ['required_without:bundles', 'array', 'max:50'],
            'lines.*.menu_item_id' => ['required', 'integer', 'exists:menu_items,id'],
            'lines.*.qty' => ['required', 'integer', 'min:1', 'max:99'],
            // Per line: Laravel's `distinct` on lines.*.choice_ids.* compares across ALL lines, so two lines with the same option were refused.
            'lines.*.choice_ids' => ['array', fn (string $a, mixed $v, \Closure $fail) => ! is_array($v) || count($v) === count(array_unique($v)) || $fail('An option was picked twice for one item.')],
            'lines.*.choice_ids.*' => ['integer'],
            'lines.*.note' => ['nullable', 'string', 'max:200'],
            'lines.*.takeaway' => ['nullable', 'boolean'],
            'bundles' => ['required_without:lines', 'array', 'max:20'],
            'bundles.*.bundle_id' => ['required', 'integer', 'exists:bundles,id'],
            'bundles.*.qty' => ['required', 'integer', 'min:1', 'max:99'],
            'bundles.*.picks' => ['array'],
            'bundles.*.picks.groups' => ['array'],
            'bundles.*.picks.groups.*' => ['array'],
            'bundles.*.picks.groups.*.*' => ['array'],
            'bundles.*.picks.groups.*.*.option_id' => ['required', 'integer'],
            'bundles.*.picks.groups.*.*.choice_ids' => ['array'],
            'bundles.*.picks.groups.*.*.choice_ids.*' => ['integer'],
            'bundles.*.picks.choices' => ['array'],
            'bundles.*.picks.choices.*' => ['array'],
            'bundles.*.picks.choices.*.*' => ['integer'],
            'bundles.*.note' => ['nullable', 'string', 'max:200'],
            'bundles.*.takeaway' => ['nullable', 'boolean'],
        ])->validate();
        $data += ['lines' => [], 'bundles' => []];

        try {
            return DB::transaction(function () use ($data, $by, $idempotencyKey) {
                $requests = [...array_map(fn ($r, $i) => [$r, null, "lines.$i"], $data['lines'], array_keys($data['lines'])), ...self::expandBundles($data['bundles'], $by ? 'pos' : 'qr')];
                $lines = array_map(fn ($r) => self::priceLine(...$r), $requests);
                // Priced now, at order time: a promo that ends before payment (or a QR order's acceptance) does not change the line.
                $active = MenuDiscounts::active();
                $lines = array_map(fn ($l) => MenuDiscounts::apply($l, $active), $lines);
                // A takeaway bill is takeaway as a whole: the per-line flag only means something on dine-in.
                $data['type'] === 'takeaway' && $lines = array_map(fn ($l) => [...$l, 'takeaway' => false], $lines);
                $needs = self::sumNeeds(array_map(fn ($l) => [$l['item'], $l['choice_ids'], $l['qty']], $lines));
                $cashierDineIn = $by && $data['type'] === 'dine_in';

                // Lock order everywhere: table → open shift → ingredients (id order), so this never deadlocks with accept/void.
                $bill = $data['type'] === 'dine_in' ? self::openBillFor($data, $by !== null) : (($data['bill_id'] ?? null) ? self::heldTakeaway((int) $data['bill_id'], $by) : self::newBill($data));
                $by && ShiftService::assertOpen(); // a guest's QR order may wait; accepting it needs the shift
                // Stock leaves now for a cashier dine-in, so it holds the rows; others only check.
                $cashierDineIn ? self::holdStock($needs) : Availability::assertCovers($needs);
                $order = Order::forceCreate([
                    'bill_id' => $bill->id,
                    'number' => Numbers::order(),
                    'source' => $by ? 'cashier' : 'qr',
                    'status' => $cashierDineIn ? 'pending' : 'waiting',
                    'idempotency_key' => $idempotencyKey,
                    'created_by' => $by?->id,
                    // The bill keeps its first guest; each order remembers who actually placed it.
                    'ordered_by' => $by?->name ?? $data['guest_name'],
                    'device_id' => $by ? null : ($data['device_id'] ?? null),
                    'accepted_by' => $cashierDineIn ? $by->id : null,
                    'accepted_at' => $cashierDineIn ? now() : null,
                ]);
                foreach ($lines as $line) {
                    $order->lines()->forceCreate(collect($line)->except('item')->all());
                }
                if ($cashierDineIn) {
                    self::deduct($order);
                }
                OrderUpdated::send($order);
                // A QR order only waits (it joins the bill when accepted); a takeaway is an open bill only when the cashier holds it, not on Pay now.
                $by || self::announce($order, 'qr');
                $cashierDineIn && self::announce($order, 'cook');
                ($cashierDineIn || ($by && (($data['hold'] ?? false) || ($data['bill_id'] ?? null)))) && self::announce($order, 'bill');

                return $order;
            });
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent retry with the same key won the insert: hand back its order.
            $existing = Order::firstWhere('idempotency_key', $idempotencyKey) ?? throw $e;

            return self::sameRequest($existing, $data, $by);
        }
    }

    /** A key may only replay its own order: same source and table, never someone else's order. */
    private static function sameRequest(Order $existing, array $data, ?User $by): Order
    {
        if ($existing->source !== ($by ? 'cashier' : 'qr') || (int) $existing->bill->table_id !== (int) ($data['table_id'] ?? 0)
            || (isset($data['bill_id']) && (int) $data['bill_id'] !== (int) $existing->bill_id)) {
            throw new ConflictHttpException('This idempotency key belongs to another order');
        }

        return $existing;
    }

    /** waiting → pending and deduct stock; a repeat (or a later status) is a no-op. */
    public static function accept(Order $order, User $by): Order
    {
        return DB::transaction(function () use ($order, $by) {
            $bill = Bill::lockForUpdate()->findOrFail($order->bill_id); // bill before order, as PaymentService locks
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->status !== 'waiting') {
                return $order;
            }
            $bill->split_mode === 'equal' && throw ValidationException::withMessages(['order' => self::SPLIT_REFUSAL]);
            ShiftService::assertOpen();
            $order->forceFill(['status' => 'pending', 'accepted_by' => $by->id, 'accepted_at' => now()])->save();
            // No stock check: an accept may push stock negative (race for the last portion); the kitchen is never blocked.
            self::deduct($order);
            OrderUpdated::send($order);
            self::announce($order, 'cook');
            self::announce($order, 'bill');

            return $order;
        });
    }

    public static function reject(Order $order, User $by, string $reason): Order
    {
        return DB::transaction(function () use ($order, $by, $reason) {
            $bill = Bill::lockForUpdate()->findOrFail($order->bill_id); // bill before order, as PaymentService locks
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->status !== 'waiting') {
                throw ValidationException::withMessages(['status' => 'Only a waiting order can be rejected']);
            }
            if (trim($reason) === '') {
                throw ValidationException::withMessages(['reason' => 'Give a reason']);
            }
            $order->forceFill(['status' => 'rejected', 'reject_reason' => $reason])->save();
            PaymentService::closeIfDone($bill);
            Audit::log('order.reject', $order, ['reason' => $reason, 'by' => $by->id]);
            OrderUpdated::send($order);

            return $order;
        });
    }

    /** pending → cooking → ready → served (dine-in) | picked_up (takeaway); nothing else. */
    public static function advance(Order $order, string $to, User $by): Order
    {
        return DB::transaction(function () use ($order, $to) {
            $order = Order::with('bill')->lockForUpdate()->findOrFail($order->id);
            $next = $order->status === 'ready' ? ($order->bill->type === 'dine_in' ? 'served' : 'picked_up') : (self::NEXT[$order->status] ?? null);
            if ($to !== $next) {
                throw ValidationException::withMessages(['status' => "Cannot move order from {$order->status} to {$to}"]);
            }
            $stamp = ['cooking' => 'cooking_at', 'ready' => 'ready_at'][$to] ?? 'done_at';
            $order->forceFill(['status' => $to, $stamp => now()])->save();
            OrderUpdated::send($order);
            $to === 'ready' && self::announce($order, 'ready');

            return $order;
        });
    }

    /**
     * Mark lines (a bundle as a whole) takeaway or dine-in while the order can still change.
     *
     * @param  list<int>  $lineIds
     */
    public static function setTakeaway(Order $order, array $lineIds, bool $on, User $by, ?int $units = null): void
    {
        DB::transaction(function () use ($order, $lineIds, $on, $by, $units) {
            $bill = Bill::lockForUpdate()->findOrFail($order->bill_id); // bill before order, as PaymentService locks
            $order = Order::lockForUpdate()->findOrFail($order->id);
            // An equal split fixed each share's amount (service included); a takeaway flip would change it mid-split.
            $bill->split_mode === 'equal' && throw ValidationException::withMessages(['lines' => self::SPLIT_REFUSAL]);
            $refuse = fn () => throw ValidationException::withMessages(['lines' => "This item can't change any more."]);
            $bill->type === 'dine_in' && ! in_array($order->status, ['served', 'picked_up', 'voided', 'rejected'], true) || $refuse();
            $lines = $order->lines()->whereKey($lineIds)->whereNull('voided_at')->lockForUpdate()->get();
            $lineIds !== [] && $lines->count() === count(array_unique($lineIds)) || $refuse();
            $groups = $lines->pluck('bundle_group')->filter()->unique();
            $groups->isNotEmpty() && $lines = $lines->merge($order->lines()->whereIn('bundle_group', $groups)->whereNull('voided_at')->lockForUpdate()->get())->unique('id');
            $lines->whereNotNull('payment_id')->isEmpty() || $refuse();
            // Part of one plain line (1 of 2 identical items goes home): only those units move, split off as their own line.
            if ($units !== null && $lines->count() === 1 && $groups->isEmpty() && $units < $lines->first()->qty) {
                $lines = new Collection([self::splitLine($lines->first(), $units)]);
            }
            OrderLine::whereKey($lines->modelKeys())->update(['takeaway' => $on]);
            Audit::log('order.takeaway', $order, ['lines' => $lines->modelKeys(), 'takeaway' => $on, 'by' => $by->id]);
            OrderUpdated::send($order);
        });
    }

    /**
     * Void lines before the kitchen starts them (waiting / pending). From Cooking on nothing is voided, whoever asks:
     * the ingredients are used, so a restaurant mistake goes through wasteMistake() instead.
     *
     * @param  list<int>  $lineIds
     *
     * @throws AuthorizationException
     */
    public static function voidLines(Order $order, array $lineIds, string $reason, User $by, bool $beforeKitchenOnly = false, ?int $units = null): void
    {
        // That prefix marks wasteMistake() lines, which the many-voids alert skips; a typed reason must not borrow it.
        str_starts_with(trim($reason), trim(self::MISTAKE)) && throw ValidationException::withMessages(['reason' => 'Use "Waste: restaurant mistake" for a kitchen mistake.']);
        DB::transaction(function () use ($order, $lineIds, $reason, $by, $beforeKitchenOnly, $units) {
            $bill = Bill::lockForUpdate()->findOrFail($order->bill_id); // bill before order, as PaymentService locks
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($beforeKitchenOnly) {
                // The bill's remove/−: a repeat of one that went through changes nothing (stock came back once).
                $mine = $order->lines()->whereKey($lineIds);
                if ($lineIds !== [] && (clone $mine)->count() === count(array_unique($lineIds)) && $mine->whereNull('voided_at')->doesntExist()) {
                    return;
                }
            }
            // Checked under the order lock the kitchen's advance() also takes, so a void that lost the race to the kitchen is refused.
            if (in_array($order->status, self::IN_KITCHEN, true)) {
                throw ValidationException::withMessages(['lines' => "This item is already being cooked and can't be voided."]);
            }
            if (! in_array($order->status, ['waiting', 'pending'], true)) {
                throw ValidationException::withMessages(['status' => "A {$order->status} order cannot be voided"]);
            }
            if (! $by->can('pos.void_before_kitchen')) {
                throw new AuthorizationException('You cannot void orders');
            }
            if (trim($reason) === '') {
                throw ValidationException::withMessages(['reason' => 'Give a reason']);
            }
            $lines = self::openLines($bill, $order, $lineIds, 'voided');
            if ($units !== null && ($lines->count() > 1 || $lines->first()->bundle_group || $units > $lines->first()->qty)) {
                throw ValidationException::withMessages(['lines' => 'Only part of one plain line can be voided; remove a bundle as a whole']);
            }
            self::voidLocked($bill, $order, $lines, $reason, $by, null, $units);
            Notify::safely(fn () => self::checkVoids($by));
        });
    }

    /**
     * A restaurant mistake (wrong dish, dropped, quality) on an item the kitchen already started: no PIN. The lines leave the bill
     * (marked voided, so totals and splits drop them), their stock stays out as waste, and the Owner and the kitchen are told.
     *
     * @param  list<int>  $lineIds
     */
    public static function wasteMistake(Order $order, array $lineIds, string $reason, User $by): void
    {
        DB::transaction(function () use ($order, $lineIds, $reason, $by) {
            $bill = Bill::lockForUpdate()->findOrFail($order->bill_id); // bill before order, as PaymentService locks
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if (! in_array($order->status, self::IN_KITCHEN, true)) {
                throw ValidationException::withMessages(['lines' => in_array($order->status, ['waiting', 'pending'], true)
                    ? 'The kitchen has not started this item: use Void instead.' : "A {$order->status} order cannot be changed"]);
            }
            if (trim($reason) === '') {
                throw ValidationException::withMessages(['reason' => 'Give a reason']);
            }
            self::voidLocked($bill, $order, self::openLines($bill, $order, $lineIds, 'wasted'), self::MISTAKE.trim($reason), $by, null);
        });
    }

    /**
     * The open lines asked for, locked, a bundle pulled in whole; refused when any is paid or an equal split fixed the total.
     *
     * @param  list<int>  $lineIds
     * @return Collection<int, OrderLine>
     */
    private static function openLines(Bill $bill, Order $order, array $lineIds, string $verb): Collection
    {
        $lines = $order->lines()->with('menuItem')->whereKey($lineIds)->whereNull('voided_at')->lockForUpdate()->get();
        if ($lineIds === [] || $lines->count() !== count(array_unique($lineIds))) {
            throw ValidationException::withMessages(['lines' => 'Pick open lines of this order']);
        }
        // A bundle goes as a whole: pulling in the rest of its group is what makes the paid check below cover all of it.
        $groups = $lines->pluck('bundle_group')->filter()->unique();
        $groups->isNotEmpty() && $lines = $lines->merge($order->lines()->with('menuItem')->whereIn('bundle_group', $groups)->whereNull('voided_at')->lockForUpdate()->get());
        if ($paid = $lines->whereNotNull('payment_id')->first()) {
            throw ValidationException::withMessages(['lines' => $paid->bundle_group ? "{$paid->bundle_name} is already partly paid, so it cannot be {$verb}" : "A paid line cannot be {$verb}"]);
        }
        // An equal split fixes the bill total with its first share; guests paying by item are not affected (their remaining lines just shrink).
        if ($bill->split_mode === 'equal') {
            throw ValidationException::withMessages(['lines' => "The bill is split equally and already partly paid: lines can no longer be {$verb}"]);
        }

        return $lines;
    }

    /**
     * Move $n units of a line to a copy (pointing at the root line) and return the copy; its promo/discount share is intdiv(d×n, qty), the original keeps the rest.
     * Caller holds the locks.
     */
    public static function splitLine(OrderLine $l, int $n): OrderLine
    {
        $d = (int) $l->discount_amount;
        $share = intdiv($d * $n, $l->qty);
        $copy = $l->replicate()->forceFill(['qty' => $n, 'split_from_id' => $l->split_from_id ?? $l->id, 'discount_amount' => $share]);
        $l->forceFill(['qty' => $l->qty - $n, 'discount_amount' => $d - $share]);
        if ($l->discount_type === 'amount') {
            $copy->discount_value = $share;
            $l->discount_value = $d - $share;
        }
        $copy->save();
        $l->save();

        return $copy;
    }

    /**
     * Void lines and move their stock: return_void before the kitchen started; waste_void after, which only wasteMistake() reaches.
     * Caller holds the transaction and the bill, order and line locks, and has checked who may do it.
     *
     * @param  Collection<int, OrderLine>  $lines  with menuItem
     */
    public static function voidLocked(Bill $bill, Order $order, Collection $lines, string $reason, User $by, ?User $approver, ?int $units = null): void
    {
        $beforeKitchen = in_array($order->status, ['waiting', 'pending'], true);
        $part = $units !== null && $units < $lines->first()->qty ? $lines->first() : null; // voidLines allows $units on one plain line only

        // A split line's copies (split_from_id) share the sale stock moved on their root. Per root, a void returns
        // (what the group still holds out) × (units voided) / (units of the group not yet voided, paid or not): paid units keep
        // their share out, and the group's last void returns exactly what is left. In ingredient-id order to avoid deadlocks.
        $root = fn (OrderLine $l) => $l->split_from_id ?? $l->id;
        if ($part) {
            // The voided units move to a copy of the line, as a split payment moves the units it pays (PaymentService::takeUnits).
            // Made before the stock moves so they point at the voided copy (still in its root's group).
            $copy = self::splitLine($part, $units);
            $lines = $lines->make([$copy]);
        }
        $roots = $lines->map($root)->unique()->values();
        $group = OrderLine::whereIn('id', $roots)->orWhereIn('split_from_id', $roots)->get();
        $moves = StockMovement::whereIn('type', ['sale', 'return_void'])->where('reference_type', (new OrderLine)->getMorphClass())
            ->whereIn('reference_id', $group->modelKeys())->orderBy('ingredient_id')->get();
        $ingredients = Ingredient::whereKey($moves->pluck('ingredient_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($roots as $r) {
            $mine = $group->filter(fn (OrderLine $l) => $root($l) === $r)->modelKeys();
            $at = $lines->first(fn (OrderLine $l) => $root($l) === $r);
            $n = $lines->filter(fn (OrderLine $l) => $root($l) === $r)->sum('qty');
            $holding = $group->whereIn('id', $mine)->whereNull('voided_at')->sum('qty');
            $what = "{$n} × {$at->name}";
            foreach ($moves->whereIn('reference_id', $mine)->groupBy('ingredient_id') as $id => $ms) {
                $sale = $ms->firstWhere('type', 'sale') ?? $ms->first();
                $beforeKitchen
                    ? StockLedger::move($ingredients[$id], -$ms->sum('qty_change') * $n / $holding, 'return_void', $at, "Return (void) · {$what}", $sale->unit_cost)
                    : StockLedger::move($ingredients[$id], 0, 'waste_void', $at, "{$reason} · {$what}", $sale->unit_cost);
            }
        }
        OrderLine::whereKey($lines->modelKeys())->update([
            'voided_at' => now(), 'void_reason' => $reason, 'voided_by' => $by->id, 'void_approved_by' => $approver?->id,
        ]);
        $beforeKitchen || Notify::safely(fn () => self::announceWaste($order, $lines, $reason, $by));
        if (! $order->lines()->whereNull('voided_at')->exists()) {
            $order->forceFill(['status' => 'voided'])->save();
        }
        PaymentService::closeIfDone($bill);
        Audit::log($beforeKitchen ? 'order.void' : 'order.waste_mistake', $order, ['lines' => $lines->modelKeys(), 'reason' => $reason, 'approved_by' => $approver?->id]);
        OrderUpdated::send($order);
    }

    /**
     * A paid takeaway goes to the kitchen: waiting → pending, stock checked and deducted as for a cashier dine-in order.
     * Caller holds the transaction and the bill lock.
     *
     * @param  Collection<int, Order>  $orders
     */
    public static function release(Collection $orders, User $by): void
    {
        $orders->load('lines.menuItem');
        self::holdStock(self::sumNeeds($orders->flatMap->lines->whereNull('voided_at')->map(fn (OrderLine $l) => [$l->menuItem, $l->choice_ids, $l->qty])->values()->all()));
        foreach ($orders as $order) {
            $order->forceFill(['status' => 'pending', 'accepted_by' => $by->id, 'accepted_at' => now()])->save();
            self::deduct($order);
            OrderUpdated::send($order);
            self::announce($order, 'cook');
        }
    }

    /** Lines the kitchen had, written off as a restaurant mistake: stop cooking, it is logged as waste. One notice per action. */
    private static function announceWaste(Order $order, Collection $lines, string $reason, User $by): void
    {
        $what = $lines->map(fn (OrderLine $l) => "{$l->qty} × {$l->name}")->implode(', ');
        Notify::event('item_voided_after_cooking', ['title' => "Item wasted · {$order->number}", 'detail' => "$what · $reason · by {$by->name}", 'subject' => "order:{$order->id}"], 'void:'.$lines->min('id'));
    }

    /**
     * More voids by one cashier in the open shift than the limit tells the Owner, once per cashier and shift. Counts voided lines of unpaid
     * orders by that cashier since the shift opened (the cancelled paid lines of a refund are not voids by choice). A limit of 0 tells on the first one.
     */
    private static function checkVoids(User $by): void
    {
        $shift = ShiftService::current();
        if (! $shift) {
            return;
        }
        $voided = OrderLine::where('voided_by', $by->id)->whereNull('payment_id')->where('voided_at', '>=', $shift->opened_at)
            ->where('void_reason', 'not like', self::MISTAKE.'%'); // a restaurant mistake is not the cashier's void
        // A bundle is one void however many lines it has.
        $n = (clone $voided)->whereNull('bundle_group')->count() + (clone $voided)->whereNotNull('bundle_group')->distinct()->count('bundle_group');
        $limit = NotifyEvents::limit('notify_voids_per_shift');
        $n > $limit && Notify::event('many_voids', ['title' => "Many voids · {$by->name}", 'detail' => "$n voided items in this shift (limit $limit)",
            'subject' => "voids:{$shift->id}:{$by->id}", 'action' => ['label' => 'View orders', 'url' => '/orders']], "voids:{$shift->id}:{$by->id}");
    }

    /** Sound/popup notices that already existed as page logic, now routed through the matrix: a QR order waits, the kitchen has a new order, an order is Ready. */
    private static function announce(Order $order, string $what): void
    {
        // Building the text reads relations; whatever goes wrong there must never undo the order itself.
        // safely() runs it in a savepoint: a failed query here would otherwise abort the whole Postgres transaction of the order.
        Notify::safely(fn () => self::announceUnsafe($order, $what));
    }

    private static function announceUnsafe(Order $order, string $what): void
    {
        $order->loadMissing('bill.diningTable', 'lines');
        $bill = $order->bill;
        $where = $bill->type === 'dine_in' ? ($bill->diningTable?->name ?? 'Dine in') : 'Takeaway'.($bill->pickup_number ? " {$bill->pickup_number}" : '');
        $items = $order->lines->whereNull('voided_at')->sum('qty');
        $subject = ['subject' => "order:{$order->id}"];
        // k = this order's place among the bill's orders on it, in the order they joined (a held takeaway is not on it yet, so it is its own first).
        $k = $what === 'bill' ? $bill->orders()->whereIn('status', ['pending', 'cooking', 'ready', 'served', 'picked_up'])->where('id', '!=', $order->id)->count() + 1 : 0;
        $guest = $bill->guest_name;
        $table = $bill->type === 'dine_in' ? ($bill->diningTable?->name ?? 'Dine in') : 'Takeaway';
        match ($what) {
            'bill' => $k <= 1
                ? Notify::event('bill_opened', [...$subject, 'title' => "Open bill · $table · $guest", 'detail' => "$items items"], "order:{$order->id}:bill")
                : Notify::event('bill_items_added', [...$subject, 'title' => "Items added · $table · $guest", 'detail' => "+$items items (order $k)"], "order:{$order->id}:bill"),
            'qr' => Notify::event('qr_order_waiting', [...$subject, 'title' => "New QR order · $where", 'detail' => "{$bill->guest_name} · $items items · just now",
                'popup_actions' => [['label' => 'View', 'url' => '/pos?panel=incoming', 'variant' => 'ghost', 'can' => 'pos.order'], ['label' => 'Accept', 'url' => "/orders/{$order->id}/accept", 'method' => 'post', 'can' => 'pos.accept_qr']]],
                "order:{$order->id}:qr"),
            'ready' => Notify::event('order_ready', [...$subject, 'title' => ($bill->type === 'dine_in' ? 'Ready to serve' : 'Ready for pick up')." · {$order->number}", 'detail' => "$where · {$bill->guest_name}",
                'popup_actions' => [['label' => $bill->type === 'dine_in' ? 'Mark served' : 'Mark picked up', 'url' => "/orders/{$order->id}/status", 'method' => 'post', 'data' => ['to' => $bill->type === 'dine_in' ? 'served' : 'picked_up'], 'can' => 'pos.mark_served']]],
                "order:{$order->id}:ready"),
            'cook' => Notify::event('new_order_to_cook', [...$subject, 'title' => "New order · {$order->number} · $where", 'detail' => "$items items"], "order:{$order->id}:cook"),
        };
    }

    /** Hold the ingredient rows (id order) through the check so two sales cannot both take the last portion. */
    private static function holdStock(array $needs): void
    {
        Ingredient::whereKey(array_keys($needs))->orderBy('id')->lockForUpdate()->get();
        Availability::assertCovers($needs);
    }

    /**
     * Bundle requests become the line requests of their units, priced by Bundles (never by the client).
     *
     * @return list<array{0: array, 1: int, 2: string}> [line request, unit price, error key]
     */
    private static function expandBundles(array $bundles, string $channel): array
    {
        $requests = [];
        foreach ($bundles as $i => $req) {
            $bundle = Bundle::findOrFail($req['bundle_id']);
            Bundles::available($bundle, $channel) || throw ValidationException::withMessages(["bundles.{$i}.bundle_id" => "{$bundle->name} is not available right now"]);
            $units = self::onBundle("bundles.$i", '', fn () => Bundles::expand($bundle, $req['picks'] ?? [], $req['qty']));
            if (filled($req['note'] ?? null)) {
                // The kitchen reads it once: on the first unit whose item takes notes.
                $takes = MenuItem::whereKey(array_column($units, 'menu_item_id'))->where('allow_notes', true)->pluck('id');
                $at = array_find_key($units, fn ($u) => $takes->contains($u['menu_item_id']))
                    ?? throw ValidationException::withMessages(["bundles.{$i}.note" => "{$bundle->name} does not take a note"]);
                $units[$at]['note'] = $req['note'];
            }
            foreach ($units as $u) {
                $u['takeaway'] = (bool) ($req['takeaway'] ?? false);
                $price = $u['unit_price'];
                unset($u['unit_price']);
                $requests[] = [$u, $price, "bundles.$i"];
            }
        }

        return $requests;
    }

    /** Run a check on one bundle of the request: a refusal comes back under that bundle's key, so the cart can say which one to remove. */
    private static function onBundle(string $key, string $prefix, callable $check): mixed
    {
        try {
            return $check();
        } catch (ValidationException $e) {
            throw ValidationException::withMessages([$key => $prefix.$e->getMessage()]);
        }
    }

    /** Price and snapshot one requested line from the database; request prices are never read. */
    private static function priceLine(array $req, ?int $bundlePrice, string $key): array
    {
        $item = MenuItem::with('optionGroups.choices')->findOrFail($req['menu_item_id']);
        $choiceIds = array_values(array_unique($req['choice_ids'] ?? []));
        $choices = $item->optionGroups->flatMap->choices->whereIn('id', $choiceIds);
        if ($choices->count() !== count($choiceIds)) {
            throw ValidationException::withMessages(["{$key}.choice_ids" => "A chosen option is not an option of {$item->name}"]);
        }
        foreach ($item->optionGroups as $group) {
            $n = $choices->where('option_group_id', $group->id)->count();
            if ($group->isRequired() && $n < $group->min_select) {
                throw ValidationException::withMessages(["{$key}.choice_ids" => "Choose {$group->name} for {$item->name}"]);
            }
            if ($n > $group->max_select) {
                throw ValidationException::withMessages(["{$key}.choice_ids" => "Choose at most {$group->max_select} {$group->name} for {$item->name}"]);
            }
        }
        // Sold out, inactive or out-of-stock choices, and stock for this line alone.
        $check = fn () => Availability::assertOrderable($item, $choiceIds, $req['qty']);
        isset($req['bundle_name']) ? self::onBundle($key, "{$req['bundle_name']}: ", $check) : $check();

        return [
            'item' => $item,
            'menu_item_id' => $item->id,
            'name' => $item->name,
            'qty' => $req['qty'],
            'unit_price' => $bundlePrice ?? max(0, $item->price + (int) $choices->sum('price_delta')),
            ...array_intersect_key($req, ['bundle_id' => 1, 'bundle_name' => 1, 'bundle_group' => 1, 'bundle_units' => 1]),
            'options' => $choices->map(fn ($c) => ['group' => $item->optionGroups->find($c->option_group_id)->name, 'choice' => $c->name, 'delta' => $c->price_delta])->values()->all(),
            'choice_ids' => $choiceIds,
            'note' => $item->allow_notes ? ($req['note'] ?? null) : null,
            'takeaway' => (bool) ($req['takeaway'] ?? false),
        ];
    }

    /**
     * @param  list<array{0: MenuItem, 1: list<int>, 2: int}>  $lines  [item, choice ids, qty]
     * @return array<int, float>
     */
    private static function sumNeeds(array $lines): array
    {
        $needs = [];
        foreach ($lines as [$item, $choiceIds, $qty]) {
            foreach ($item->ingredientNeeds($choiceIds) as $id => $need) {
                $needs[$id] = ($needs[$id] ?? 0) + $need * $qty;
            }
        }

        return $needs;
    }

    /** Locks the table row so two first orders for one table end on one bill. */
    private static function openBillFor(array $data, bool $cashier): Bill
    {
        $table = Table::lockForUpdate()->find($data['table_id']);
        if (! $table?->is_active) {
            throw ValidationException::withMessages(['table_id' => 'This table is not taking orders']);
        }

        // Locked so an order cannot land on a bill a payment is closing (that payment holds the bill row).
        $bill = Bill::where('table_id', $table->id)->where('status', 'open')->lockForUpdate()->first();
        // An equal split fixes what the guests owe, so nothing may join it; a split by item takes new lines (unassigned) until every line is paid.
        $bill?->split_mode === 'equal' && throw ValidationException::withMessages(['table_id' => self::SPLIT_REFUSAL]);

        // Paid early and not served yet: the same guest may order more, on a new bill. Only the cashier's order takes the guest over; a QR guest typed their own.
        if (! $bill) {
            $early = $cashier ? Bill::holdingTable()->where('table_id', $table->id)->first() : null;

            return self::newBill($early ? [...$data, 'guest_name' => $early->guest_name, 'guest_phone' => $data['guest_phone'] ?? $early->guest_phone] : $data, $table);
        }
        // A phone given later still makes the bill's guest a customer. Only under the same name (a friend at the table may order with their own phone),
        // and from a QR guest only on a phone that already ordered on this bill: the bill's name shows to anyone at the table, so it proves nothing.
        $sameGuest = $cashier || (($data['device_id'] ?? null) && $bill->orders()->where('device_id', $data['device_id'])->exists());
        if ($sameGuest && ! $bill->guest_phone && ($data['guest_phone'] ?? null) && mb_strtolower(trim($data['guest_name'])) === mb_strtolower(trim($bill->guest_name))) {
            $bill->forceFill(['guest_phone' => $data['guest_phone']])->save();
            Customers::link($bill);
        }

        return $bill;
    }

    /** The open, unpaid takeaway a cashier adds to; locked like openBillFor so a payment closing it cannot interleave. */
    private static function heldTakeaway(int $id, ?User $by): Bill
    {
        $by || throw ValidationException::withMessages(['bill_id' => 'Only the cashier can add to an unpaid takeaway']);
        $bill = Bill::whereKey($id)->lockForUpdate()->first();
        if (! $bill || $bill->type !== 'takeaway') {
            throw ValidationException::withMessages(['bill_id' => 'This is not an unpaid takeaway']);
        }
        if ($bill->status !== 'open' || $bill->payments()->exists()) {
            throw ValidationException::withMessages(['bill_id' => 'This takeaway is already paid. Start a new takeaway.']);
        }

        return $bill;
    }

    private static function newBill(array $data, ?Table $table = null): Bill
    {
        $bill = Bill::create([
            'number' => Numbers::bill(),
            'type' => $data['type'],
            'table_id' => $table?->id,
            'guest_name' => $data['guest_name'],
            'guest_phone' => $data['guest_phone'] ?? null,
            'business_date' => BusinessDay::date()->toDateString(),
            'is_new_table' => $table !== null,
            'opened_at' => now(),
        ]);
        Customers::link($bill); // only a guest with a phone number becomes a customer

        return $bill;
    }

    /** One sale movement per ingredient per line, from the line's own snapshot (deleted choices just drop out). */
    private static function deduct(Order $order): void
    {
        $lines = $order->lines()->with('menuItem')->whereNull('voided_at')->get();
        $moves = [];
        foreach ($lines as $line) {
            foreach ($line->menuItem->ingredientNeeds($line->choice_ids) as $id => $need) {
                $need > 0 && $moves[] = [$id, $line, $need * $line->qty];
            }
        }
        usort($moves, fn ($a, $b) => $a[0] <=> $b[0]);
        $ingredients = Ingredient::whereKey(array_column($moves, 0))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($moves as [$id, $line, $qty]) {
            StockLedger::move($ingredients[$id], -$qty, 'sale', $line, "{$order->number} · {$line->qty} × {$line->name}");
        }
    }
}
