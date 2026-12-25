<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Cash payment of some or all open lines of a bill (split by item = several payments).
 * Lock order: bill → its orders → their lines → open shift → (takeaway) ingredients in id order.
 */
class PaymentService
{
    /**
     * @param  list<int>  $lineIds
     * @param  array<int, array{type: ?string, value: int}>  $lineDiscounts  keyed by line id
     * @param  array{type: ?string, value: int}|null  $billDiscount  applies to the lines in this payment only
     * @param  array{guest: int, parts: int, units?: array<int, int>, name?: ?string}|null  $split  pay these lines as one guest of a split dine-in bill (no discounts: the bill total is fixed once guests pay separately).
     *                                                     `units` (line id → quantity) pays part of a line: those units move to a line of their own.
     *                                                     Each guest's tax and rounding are computed separately, so the guests' totals can exceed a single payment of the whole bill by up to N×(rounding−1) rupiah.
     *
     * @throws AuthorizationException
     */
    public static function pay(Bill $bill, array $lineIds, array $lineDiscounts, ?array $billDiscount, int $received, string $key, User $by, ?array $split = null, string $method = 'cash'): Payment
    {
        if (! $by->can('pos.order')) {
            throw new AuthorizationException('You cannot take payments');
        }

        return self::idempotent($bill, $key, function (Bill $bill) use ($lineIds, $lineDiscounts, $billDiscount, $received, $key, $by, $split, $method) {
            if ($bill->status !== 'open') {
                throw ValidationException::withMessages(['bill' => 'This bill is already closed']);
            }
            self::guardGuest($bill, $split);
            $orders = $bill->orders()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lines = OrderLine::whereIn('order_id', $orders->keys())->orderBy('id')->lockForUpdate()->get();

            $open = $lines->filter(fn (OrderLine $l) => $l->voided_at === null && $l->payment_id === null && self::payable($orders[$l->order_id], $bill));
            $ids = array_values(array_unique($lineIds));
            $paying = $open->whereIn('id', $ids)->values();
            if ($ids === [] || $paying->count() !== count($ids)) {
                throw ValidationException::withMessages(['lines' => 'Pick unpaid lines of this bill']);
            }
            if ($bill->type === 'takeaway' && $paying->count() !== $open->count()) {
                throw ValidationException::withMessages(['lines' => 'A takeaway is paid in one go']);
            }
            if (array_diff(array_keys($lineDiscounts), $ids) !== []) {
                throw ValidationException::withMessages(['line_discounts' => 'A discount is for a line not in this payment']);
            }
            // A line entry equal to the stored discount (or none) keeps the order-time price, promo included; anything else is a manual discount.
            $changed = $paying->filter(function (OrderLine $l) use ($lineDiscounts) {
                $d = $lineDiscounts[$l->id] ?? null;

                return $d !== null && [$l->discount_type, (int) $l->discount_value] !== [$d['value'] !== 0 ? $d['type'] : null, $d['value']];
            })->modelKeys();
            // A menu promo is fixed at order time, for every role: fix a wrong one in Promotions → Discounts.
            if ($paying->whereIn('id', $changed)->whereNotNull('menu_discount_id')->isNotEmpty()) {
                throw ValidationException::withMessages(['line_discounts' => "Promo discounts can't be changed. Edit the promo in Promotions → Discounts."]);
            }
            $discounted = ($billDiscount['value'] ?? 0) !== 0 || $changed !== [];
            if ($discounted && ! $by->can('pos.discount')) {
                throw new AuthorizationException('You cannot give discounts');
            }
            if ($split !== null && $discounted) {
                throw ValidationException::withMessages(['discount' => 'No discounts once the bill is split: give them before splitting']);
            }
            $shift = Shift::whereNull('closed_at')->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['shift' => 'Open a shift first']);
            $paying = self::takeUnits($paying, $split['units'] ?? []);
            $pricing = self::pricing($bill);

            try {
                $quoteLines = $paying->map(function (OrderLine $l) use ($lineDiscounts, $changed) {
                    $amount = $l->qty * $l->unit_price;
                    if (in_array($l->id, $changed, true)) {
                        $d = $lineDiscounts[$l->id];
                        $l->forceFill(['discount_type' => $d['value'] !== 0 ? $d['type'] : null, 'discount_value' => $d['value'], 'discount_amount' => BillMath::lineDiscount($amount, $d['type'], $d['value']), 'menu_discount_id' => null]);
                    }

                    return ['amount' => $amount, 'discount' => $l->discount_amount, 'takeaway' => (bool) ($l->takeaway ?? false)];
                })->all();
                $billType = ($billDiscount['value'] ?? 0) !== 0 ? ($billDiscount['type'] ?? null) : null;
                $q = BillMath::quote($quoteLines, $billDiscount['type'] ?? null, $billDiscount['value'] ?? 0, ...$pricing);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['discount' => $e->getMessage()]);
            }
            // QRIS is paid to the penny from the guest's phone: nothing to count, no change.
            $qris = $method === 'qris';
            $qris && $received = $q['total'];
            $methodId = DB::table('payment_methods')->where('is_active', true)->when($qris, fn ($m) => $m->where('name', 'QRIS'), fn ($m) => $m->where('is_cash', true))->value('id')
                ?? throw ValidationException::withMessages(['payment_method' => $qris ? 'QRIS is not set up.' : 'No active cash payment method']);
            if ($received < $q['total']) {
                throw ValidationException::withMessages(['received' => 'Cash received is less than the total']);
            }

            if ($bill->type === 'takeaway') {
                // Pickup number first so the kitchen/TV broadcast in release() carries it; a failed stock check rolls both back.
                $bill->forceFill(['pickup_number' => $bill->pickup_number ?? Numbers::pickup()])->save();
                $waiting = $orders->where('status', 'waiting')->values();
                $waiting->each(fn (Order $o) => $o->setRelation('bill', $bill));
                OrderService::release($waiting, $by);
            }

            $payment = Payment::forceCreate([
                'bill_id' => $bill->id,
                'shift_id' => $shift->id,
                'payment_method_id' => $methodId,
                'user_id' => $by->id,
                'idempotency_key' => $key,
                'guest_no' => $split['guest'] ?? null,
                'guest_name' => $split['name'] ?? null,
                'subtotal' => $q['subtotal'],
                'bill_discount_type' => $billType,
                'bill_discount_value' => $billDiscount['value'] ?? 0,
                'bill_discount_amount' => $q['bill_discount'],
                'tax' => $q['tax'],
                ...self::stored($pricing),
                'service' => $q['service'],
                'rounding' => $q['rounding'],
                'total' => $q['total'],
                'received' => $received,
                'change' => $received - $q['total'],
            ]);
            $paying->each(fn (OrderLine $l) => $l->forceFill(['payment_id' => $payment->id])->save());
            self::closeIfDone($bill);
            Audit::log('payment.received', $payment, ['bill' => $bill->number, 'total' => $q['total'], 'discounted' => $discounted]);

            return $payment;
        });
    }

    /**
     * Pay one equal share of a dine-in bill: total ÷ parts in whole rupiah, the last share takes the remainder.
     * The bill total (tax, service and rounding applied once to all open lines) is locked by the first share; tax/service/rounding are
     * shared out in proportion so the shares add up to the bill exactly. The bill closes with the last share.
     *
     * @throws AuthorizationException
     */
    public static function payShare(Bill $bill, int $parts, int $received, string $key, User $by, ?string $name = null): Payment
    {
        if (! $by->can('pos.order')) {
            throw new AuthorizationException('You cannot take payments');
        }

        return self::idempotent($bill, $key, function (Bill $bill) use ($parts, $received, $key, $by, $name) {
            if ($bill->status !== 'open' || $bill->type !== 'dine_in') {
                throw ValidationException::withMessages(['bill' => $bill->status !== 'open' ? 'This bill is already closed' : 'Only a dine-in bill can be split']);
            }
            // Equal splits are retired (split by item only); a bill already split equally can still be finished.
            if ($bill->split_mode !== 'equal') {
                throw ValidationException::withMessages(['bill' => 'Split by item instead.']);
            }
            $parts = $bill->split_parts ?? $parts;
            if ($parts < 2 || $parts > 10) {
                throw ValidationException::withMessages(['parts' => 'Split between 2 and 10 guests']);
            }
            self::guardStart($bill);
            $orders = $bill->orders()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lines = OrderLine::whereIn('order_id', $orders->keys())->orderBy('id')->lockForUpdate()->get();
            $open = $lines->filter(fn (OrderLine $l) => $l->voided_at === null && $l->payment_id === null && self::payable($orders[$l->order_id], $bill))->values();
            if ($open->isEmpty() || ($bill->split_mode === null && $lines->whereNotNull('payment_id')->isNotEmpty())) {
                throw ValidationException::withMessages(['lines' => 'Nothing left to split equally']);
            }
            $pricing = self::pricing($bill);
            $q = self::quote($open, $pricing);
            if ($bill->split_mode === 'equal' && $q['total'] !== $bill->split_total) {
                throw ValidationException::withMessages(['bill' => 'The bill changed after the split started']);
            }
            $paid = Payment::where('bill_id', $bill->id)->whereNull('refunded_at')->get(['total']);
            $no = $paid->count() + 1;
            $before = (int) $paid->sum('total');
            if ($no > $parts || $before >= $q['total']) {
                throw ValidationException::withMessages(['bill' => 'Every share is already paid']);
            }
            $share = $no === $parts ? $q['total'] - $before : intdiv($q['total'], $parts);
            // Never beyond what is left, even if the figures above ever drift.
            if ($share <= 0 || $before + $share > $q['total']) {
                throw ValidationException::withMessages(['bill' => 'This share is more than the balance']);
            }
            if ($received < $share) {
                throw ValidationException::withMessages(['received' => 'Cash received is less than the total']);
            }
            $shift = Shift::whereNull('closed_at')->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['shift' => 'Open a shift first']);
            $cash = DB::table('payment_methods')->where('is_cash', true)->where('is_active', true)->value('id')
                ?? throw ValidationException::withMessages(['payment_method' => 'No active cash payment method']);

            // Cumulative floor allocation: each part of the bill (subtotal, service, tax) adds up exactly over the shares; rounding is the plug so every row balances.
            // The plug takes off only the tax added on top of the prices: all of it before tax, none of the tax inside the prices when they include it.
            $cut = fn (int $whole) => intdiv($whole * ($before + $share), $q['total']) - intdiv($whole * $before, $q['total']);
            [$sub, $svc, $tax, $added] = [$cut($q['subtotal']), $cut($q['service']), $cut($q['tax']), $cut(BillMath::addedTax($q))];
            $bill->forceFill(['split_mode' => 'equal', 'split_parts' => $parts, 'split_total' => $q['total']])->save();
            $payment = Payment::forceCreate([
                'bill_id' => $bill->id, 'shift_id' => $shift->id, 'payment_method_id' => $cash, 'user_id' => $by->id, 'idempotency_key' => $key, 'guest_no' => $no, 'guest_name' => $name,
                'subtotal' => $sub, 'bill_discount_type' => null, 'bill_discount_value' => 0, 'bill_discount_amount' => 0, 'tax' => $tax, ...self::stored($pricing), 'service' => $svc,
                'rounding' => $share - $sub - $svc - $added, 'total' => $share, 'received' => $received, 'change' => $received - $share,
            ]);
            if ($no === $parts) {
                // Items are sold once the last share is in; they hang on the last payment so item reports count them once.
                OrderLine::whereKey($open->modelKeys())->update(['payment_id' => $payment->id]);
            }
            self::closeIfDone($bill);
            Audit::log('payment.received', $payment, ['bill' => $bill->number, 'total' => $share, 'share' => "$no/$parts"]);

            return $payment;
        });
    }

    /**
     * Where a guest pays only some units of a line, move those units to a copy of the line and pay the copy; quantities and amounts add up to the original.
     * Stock was taken when the order was accepted, so nothing moves here: the copy points at its root line. Caller holds the bill, order and line locks.
     *
     * @param  \Illuminate\Support\Collection<int, OrderLine>  $paying
     * @param  array<int, int>  $units
     * @return \Illuminate\Support\Collection<int, OrderLine>
     */
    private static function takeUnits($paying, array $units)
    {
        if (array_diff(array_keys($units), $paying->modelKeys()) !== []) {
            throw ValidationException::withMessages(['lines' => 'Pick unpaid lines of this bill']);
        }

        return $paying->map(function (OrderLine $l) use ($units) {
            $n = $units[$l->id] ?? $l->qty;
            if ($n < 1 || $n > $l->qty) {
                throw ValidationException::withMessages(['lines' => "Only {$l->qty} × {$l->name} left to pay"]);
            }
            if ($n === $l->qty) {
                return $l;
            }

            return OrderService::splitLine($l, $n); // its share of the sale stock stays on the root (OrderService::voidLocked)
        });
    }

    /** The first split payment may not start while a QR order still waits on the bill: it would stay unpaid and keep the bill open. Caller holds the bill lock. */
    private static function guardStart(Bill $bill): void
    {
        if ($bill->split_mode === null && $bill->orders()->where('status', 'waiting')->exists()) {
            throw ValidationException::withMessages(['bill' => 'Accept or reject pending QR orders first.']);
        }
    }

    /** Tax, service and rounding applied once to these lines (no discounts: they are priced at their stored discount). */
    private static function quote($lines, array $pricing): array
    {
        return BillMath::quote($lines->map(fn (OrderLine $l) => ['amount' => $l->qty * $l->unit_price, 'discount' => (int) $l->discount_amount, 'takeaway' => (bool) ($l->takeaway ?? false)])->all(), null, 0, ...$pricing);
    }

    /** The settings a payment is priced with, read once, keyed as BillMath::quote's named arguments. */
    private static function pricing(Bill $bill): array
    {
        return ['taxRate' => (int) Setting::get('tax_rate'), 'serviceRate' => self::serviceRate($bill), 'rounding' => (int) Setting::get('rounding'), 'serviceOnTakeaway' => (bool) Setting::get('service_on_takeaway'),
            'taxIncluded' => (bool) Setting::get('tax_included'), 'serviceTaxed' => (bool) Setting::get('service_taxed')];
    }

    /** How a new payment was priced, kept on it so its receipt and order figures never change after the settings do. */
    private static function stored(array $pricing): array
    {
        return ['tax_included' => $pricing['taxIncluded'], 'service_taxed' => $pricing['serviceTaxed'], 'tax_rate' => $pricing['taxRate']];
    }

    /** A whole takeaway order is charged service only while service_on_takeaway_orders is on. */
    private static function serviceRate(Bill $bill): int
    {
        return $bill->type === 'takeaway' && ! Setting::get('service_on_takeaway_orders') ? 0 : (int) Setting::get('service_rate');
    }

    /** Rules of paying lines as a guest of a split bill; the first guest payment fixes the mode and number of guests. Caller holds the bill lock. */
    private static function guardGuest(Bill $bill, ?array $split): void
    {
        if ($split === null) {
            if ($bill->split_mode !== null) {
                throw ValidationException::withMessages(['bill' => 'This bill is being split: pay each guest']);
            }

            return;
        }
        $parts = max($bill->split_parts ?? 0, $split['parts']); // guests can be added after the split started (lines ordered later), never removed
        if ($bill->type !== 'dine_in' || $bill->split_mode === 'equal') {
            throw ValidationException::withMessages(['bill' => $bill->type !== 'dine_in' ? 'Only a dine-in bill can be split' : 'This bill is split equally']);
        }
        if ($parts < 2 || $parts > 10 || $split['guest'] < 1 || $split['guest'] > $parts) {
            throw ValidationException::withMessages(['guest' => 'Pick a guest between 1 and '.$parts]);
        }
        if (Payment::where('bill_id', $bill->id)->where('guest_no', $split['guest'])->whereNull('refunded_at')->exists()) {
            throw ValidationException::withMessages(['guest' => "Guest {$split['guest']} has already paid"]);
        }
        self::guardStart($bill);
        $bill->forceFill(['split_mode' => 'guest', 'split_parts' => $parts])->save();
    }

    /** Same-key retries (also concurrent ones) hand back the first payment; $work runs under the bill row lock. */
    private static function idempotent(Bill $bill, string $key, \Closure $work): Payment
    {
        if ($existing = Payment::firstWhere('idempotency_key', $key)) {
            return self::sameBill($existing, $bill);
        }
        try {
            return DB::transaction(function () use ($bill, $key, $work) {
                $bill = Bill::lockForUpdate()->findOrFail($bill->id);
                // A retry that waited on the bill lock finds the first payment here, before the bill looks closed.
                if ($existing = Payment::firstWhere('idempotency_key', $key)) {
                    return self::sameBill($existing, $bill);
                }

                return $work($bill);
            });
        } catch (UniqueConstraintViolationException $e) {
            $existing = Payment::firstWhere('idempotency_key', $key) ?? throw $e;

            return self::sameBill($existing, $bill);
        }
    }

    /**
     * Cancel a paid takeaway the kitchen has not started: void its lines (stock returns), refund it (paid back in cash it comes out of the open shift's drawer, by transfer it does not; a cash-paid payment is always refunded in cash), bill → cancelled.
     * Lock order as pay(): bill → payment → orders → lines → open shift → ingredients (in voidLocked).
     * The caller MUST have verified $approver's PIN (User::attemptPin) before passing it: this method trusts the object.
     *
     * @throws AuthorizationException
     */
    public static function cancelTakeaway(Payment $p, string $reason, User $by, User $approver, bool $cash): void
    {
        if (! $by->can('pos.order') || ! $approver->can('pos.approve_refund')) {
            throw new AuthorizationException('A PIN from a user who can approve refunds is needed');
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason']);
        }

        DB::transaction(function () use ($p, $reason, $by, $approver, $cash) {
            $bill = Bill::lockForUpdate()->findOrFail($p->bill_id);
            $p = Payment::lockForUpdate()->findOrFail($p->id);
            if ($p->refunded_at !== null) {
                throw ValidationException::withMessages(['payment' => 'Already refunded']);
            }
            if ($bill->type !== 'takeaway' || $bill->status !== 'paid') {
                throw ValidationException::withMessages(['payment' => 'Only a paid takeaway can be cancelled']);
            }
            $orders = $bill->orders()->whereNotIn('status', ['rejected', 'voided'])->orderBy('id')->lockForUpdate()->get();
            if ($orders->contains(fn (Order $o) => $o->status !== 'pending')) {
                throw ValidationException::withMessages(['order' => 'The kitchen already started this order']);
            }
            $lines = OrderLine::with('menuItem')->whereIn('order_id', $orders->modelKeys())->whereNull('voided_at')->orderBy('id')->lockForUpdate()->get();
            $shift = Shift::whereNull('closed_at')->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['shift' => 'Open a shift first']);

            foreach ($orders as $order) {
                $order->setRelation('bill', $bill);
                OrderService::voidLocked($bill, $order, $lines->where('order_id', $order->id), $reason, $by, $approver);
            }
            $p->forceFill(['refunded_at' => now(), 'refunded_by' => $by->id, 'refund_approved_by' => $approver->id, 'refund_reason' => $reason, 'refund_shift_id' => $shift->id,
                'refund_cash' => $cash || (bool) DB::table('payment_methods')->where('id', $p->payment_method_id)->value('is_cash')])->save();
            $bill->forceFill(['status' => 'cancelled'])->save();
            Audit::log('payment.refunded', $p, ['bill' => $bill->number, 'total' => $p->total, 'reason' => $reason, 'approved_by' => $approver->id]);
            Notify::safely(fn () => Notify::event('refund_done', ['title' => "Refund · {$bill->number}", 'detail' => 'Rp '.number_format($p->total, 0, ',', '.')." · $reason · by {$by->name}",
                'subject' => "refund:{$p->id}", 'action' => ['label' => 'View orders', 'url' => '/orders']], "refund:{$p->id}"));
        });
    }

    /** Close an open bill once nothing is left to pay or waiting: paid if anything was paid, else cancelled (frees the table). Caller holds the bill lock. */
    public static function closeIfDone(Bill $bill): void
    {
        $left = OrderLine::whereNull('voided_at')->whereNull('payment_id')
            ->whereHas('order', fn ($q) => $q->where('bill_id', $bill->id)->whereNotIn('status', ['rejected', 'voided']))->exists();
        if ($bill->status === 'open' && ! $left) {
            $bill->forceFill(['status' => Payment::where('bill_id', $bill->id)->exists() ? 'paid' : 'cancelled', 'closed_at' => now()])->save();
        }
    }

    /** Accepted orders are payable; a takeaway is paid while still waiting (payment sends it to the kitchen). */
    private static function payable(Order $order, Bill $bill): bool
    {
        return in_array($order->status, ['pending', 'cooking', 'ready', 'served', 'picked_up'], true)
            || ($order->status === 'waiting' && $bill->type === 'takeaway');
    }

    private static function sameBill(Payment $existing, Bill $bill): Payment
    {
        if ($existing->bill_id !== $bill->id) {
            throw new ConflictHttpException('This idempotency key belongs to another payment');
        }

        return $existing;
    }
}
