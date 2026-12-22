<?php

namespace App\Services;

use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One open cash shift per outlet; every payment belongs to the shift open when it is taken.
 * PaymentService must lock the open shift row (lockForUpdate) so a payment cannot slip in while close() counts.
 * Task 15's refund must set payments.refund_shift_id to the currently open shift, while holding that shift row's lock.
 */
class ShiftService
{
    public const MAX_CASH = 2_000_000_000; // per amount (int4 payment columns); shift totals are bigint

    public static function current(): ?Shift
    {
        return Shift::whereNull('closed_at')->first();
    }

    /** Orders need an open shift. Holds its row (shared) until the caller's transaction ends, so the shift cannot close in between. */
    public static function assertOpen(): void
    {
        Shift::whereNull('closed_at')->sharedLock()->exists()
            || throw ValidationException::withMessages(['shift' => 'Open a shift first']);
    }

    public static function open(User $by, int $openingCash, string $key): Shift
    {
        if ($existing = Shift::firstWhere('idempotency_key', $key)) {
            return $existing;
        }
        if ($openingCash < 0 || $openingCash > self::MAX_CASH) {
            throw ValidationException::withMessages(['opening_cash' => 'Enter an amount of 0 or more']);
        }

        try {
            return DB::transaction(function () use ($by, $openingCash, $key) {
                $shift = Shift::forceCreate(['opened_by' => $by->id, 'opened_at' => now(), 'opening_cash' => $openingCash, 'idempotency_key' => $key]);
                Audit::log('shift.opened', $shift, ['opening_cash' => $openingCash]);
                // Opening the till also clocks the opener in (nothing changes when already in). A savepoint, so a failure here neither
                // aborts the till's transaction nor passes for "a shift is already open"; it is reported and the till still opens.
                try {
                    DB::transaction(fn () => AttendanceService::clockIn($by));
                } catch (\Throwable $e) {
                    report($e);
                }

                return $shift;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Either a concurrent retry of this key won (hand back its shift) or another shift is open.
            return Shift::firstWhere('idempotency_key', $key)
                ?? throw ValidationException::withMessages(['shift' => 'A shift is already open']);
        }
    }

    /** Cash payments taken in the shift, and refunds paid out of its drawer in cash (by refund_shift_id, not by payment shift). refund_cash null = old row: cash when the method is cash. */
    public static function cashTotals(Shift $s): array
    {
        $cash = DB::table('payments')->join('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')->where('payment_methods.is_cash', true);
        return [
            'sales' => (int) (clone $cash)->where('payments.shift_id', $s->id)->sum('payments.total'),
            'refunds' => (int) DB::table('payments')->join('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')
                ->where('payments.refund_shift_id', $s->id)->whereRaw('coalesce(payments.refund_cash, payment_methods.is_cash)')->sum('payments.total'),
        ];
    }

    /** QRIS sales of the shift, net of QRIS refunds it sent back by transfer (by refund_shift_id). A QRIS refunded in cash left the drawer instead. */
    public static function qrisSales(Shift $s): int
    {
        $qris = DB::table('payments')->join('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')->where('payment_methods.name', 'QRIS');

        return (int) (clone $qris)->where('payments.shift_id', $s->id)->sum('payments.total') - (int) (clone $qris)->where('payments.refund_shift_id', $s->id)->whereRaw('not coalesce(payments.refund_cash, false)')->sum('payments.total');
    }

    public static function expectedCash(Shift $s): int
    {
        ['sales' => $sales, 'refunds' => $refunds] = self::cashTotals($s);

        return $s->opening_cash + $sales - $refunds;
    }

    public static function close(Shift $s, User $by, int $counted, ?string $note): Shift
    {
        if ($counted < 0 || $counted > self::MAX_CASH) {
            throw ValidationException::withMessages(['counted_cash' => 'Enter an amount of 0 or more']);
        }

        return DB::transaction(function () use ($s, $by, $counted, $note) {
            $s = Shift::lockForUpdate()->findOrFail($s->id);
            if ($s->closed_at) {
                throw ValidationException::withMessages(['shift' => 'This shift is already closed']);
            }
            $note = trim((string) $note);
            // Expected cash is measured up to this moment, which becomes the close time.
            $s->closed_at = now();
            $expected = self::expectedCash($s);
            $difference = $counted - $expected;
            if ($difference !== 0 && $note === '') {
                throw ValidationException::withMessages(['close_note' => 'Give a reason for the difference']);
            }
            $s->forceFill(['closed_by' => $by->id, 'counted_cash' => $counted, 'expected_cash' => $expected, 'difference' => $difference, 'close_note' => $note ?: null])->save();
            Audit::log('shift.closed', $s, ['expected_cash' => $expected, 'counted_cash' => $counted, 'difference' => $difference, 'note' => $note ?: null]);
            // Short or over, the size counts: a limit of 0 tells about every difference.
            abs($difference) > NotifyEvents::limit('notify_cash_difference') && Notify::safely(fn () => Notify::event('cash_difference', [
                'title' => 'Cash difference at close shift', 'detail' => ($difference < 0 ? 'Short Rp ' : 'Over Rp ').number_format(abs($difference), 0, ',', '.').' · closed by '.$by->name.($note ? " · $note" : ''),
                'subject' => "cash:{$s->id}", 'action' => ['label' => 'View shifts', 'url' => '/shifts']], "cash:{$s->id}"));

            return $s;
        });
    }
}
