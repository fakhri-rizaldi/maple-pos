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
     *
     * @throws AuthorizationException
     */
    public static function pay(Bill $bill, array $lineIds, array $lineDiscounts, ?array $billDiscount, int $received, string $key, User $by): Payment
    {
        if (! $by->can('pos.order')) {
            throw new AuthorizationException('You cannot take payments');
        }
        $discounted = ($billDiscount['value'] ?? 0) !== 0 || collect($lineDiscounts)->contains(fn ($d) => ($d['value'] ?? 0) !== 0);
        if ($discounted && ! $by->can('pos.discount')) {
            throw new AuthorizationException('You cannot give discounts');
        }
        if ($existing = Payment::firstWhere('idempotency_key', $key)) {
            return self::sameBill($existing, $bill);
        }

        try {
            return DB::transaction(function () use ($bill, $lineIds, $lineDiscounts, $billDiscount, $received, $key, $by, $discounted) {
                $bill = Bill::lockForUpdate()->findOrFail($bill->id);
                // A same-key retry that waited on the bill lock finds the first payment here, before the bill looks closed.
                if ($existing = Payment::firstWhere('idempotency_key', $key)) {
                    return self::sameBill($existing, $bill);
                }
                if ($bill->status !== 'open') {
                    throw ValidationException::withMessages(['bill' => 'This bill is already closed']);
                }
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
                $shift = Shift::whereNull('closed_at')->lockForUpdate()->first()
                    ?? throw ValidationException::withMessages(['shift' => 'Open a shift first']);

                try {
                    $quoteLines = $paying->map(function (OrderLine $l) use ($lineDiscounts) {
                        $d = $lineDiscounts[$l->id] ?? null;
                        $type = ($d['value'] ?? 0) !== 0 ? ($d['type'] ?? null) : null;
                        $amount = $l->qty * $l->unit_price;
                        $l->forceFill(['discount_type' => $type, 'discount_value' => $d['value'] ?? 0, 'discount_amount' => BillMath::lineDiscount($amount, $d['type'] ?? null, $d['value'] ?? 0)]);

                        return ['amount' => $amount, 'discount' => $l->discount_amount];
                    })->all();
                    $billType = ($billDiscount['value'] ?? 0) !== 0 ? ($billDiscount['type'] ?? null) : null;
                    $q = BillMath::quote($quoteLines, $billDiscount['type'] ?? null, $billDiscount['value'] ?? 0,
                        (int) Setting::get('tax_rate'), (int) Setting::get('service_rate'), (int) Setting::get('rounding'));
                } catch (InvalidArgumentException $e) {
                    throw ValidationException::withMessages(['discount' => $e->getMessage()]);
                }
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

                $cash = DB::table('payment_methods')->where('is_cash', true)->where('is_active', true)->value('id')
                    ?? throw ValidationException::withMessages(['payment_method' => 'No active cash payment method']);
                $payment = Payment::forceCreate([
                    'bill_id' => $bill->id,
                    'shift_id' => $shift->id,
                    'payment_method_id' => $cash,
                    'user_id' => $by->id,
                    'idempotency_key' => $key,
                    'subtotal' => $q['subtotal'],
                    'bill_discount_type' => $billType,
                    'bill_discount_value' => $billDiscount['value'] ?? 0,
                    'bill_discount_amount' => $q['bill_discount'],
                    'tax' => $q['tax'],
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
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent retry with the same key won the insert: hand back its payment.
            $existing = Payment::firstWhere('idempotency_key', $key) ?? throw $e;

            return self::sameBill($existing, $bill);
        }
    }

    /**
     * Cancel a paid takeaway the kitchen has not started: void its lines (stock returns), pay the cash back from the open shift, bill → cancelled.
     * Lock order as pay(): bill → payment → orders → lines → open shift → ingredients (in voidLocked).
     * The caller MUST have verified $approver's PIN (User::attemptPin) before passing it: this method trusts the object.
     *
     * @throws AuthorizationException
     */
    public static function cancelTakeaway(Payment $p, string $reason, User $by, User $approver): void
    {
        if (! $by->can('pos.order') || ! $approver->can('pos.approve_refund')) {
            throw new AuthorizationException('A PIN from a user who can approve refunds is needed');
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason']);
        }

        DB::transaction(function () use ($p, $reason, $by, $approver) {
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
            $p->forceFill(['refunded_at' => now(), 'refunded_by' => $by->id, 'refund_approved_by' => $approver->id, 'refund_reason' => $reason, 'refund_shift_id' => $shift->id])->save();
            $bill->forceFill(['status' => 'cancelled'])->save();
            Audit::log('payment.refunded', $p, ['bill' => $bill->number, 'total' => $p->total, 'reason' => $reason, 'approved_by' => $approver->id]);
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
