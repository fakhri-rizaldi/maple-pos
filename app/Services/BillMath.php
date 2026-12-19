<?php

namespace App\Services;

use InvalidArgumentException;

/** Integer-rupiah bill arithmetic; the only place totals are computed. */
class BillMath
{
    /** percent: floor(amount × value / 100); amount: value. Never more than 100% or the amount, never negative. */
    public static function lineDiscount(int $lineAmount, ?string $type, int $value): int
    {
        if ($value < 0) {
            throw new InvalidArgumentException('A discount cannot be negative');
        }

        return match ($type) {
            null => $value === 0 ? 0 : throw new InvalidArgumentException('Pick percent or amount for the discount'),
            'percent' => $value <= 100 ? intdiv($lineAmount * $value, 100) : throw new InvalidArgumentException('A discount cannot be more than 100%'),
            'amount' => $value <= $lineAmount ? $value : throw new InvalidArgumentException('A discount cannot be more than the amount'),
            default => throw new InvalidArgumentException('Unknown discount type'),
        };
    }

    /**
     * Σ(amount − discount) → − bill discount → + service (not on takeaway lines unless $serviceOnTakeaway) → + tax on (that + service) → round half up to $rounding.
     *
     * @param  list<array{amount: int, discount: int, takeaway?: bool}>  $lines
     * @return array{subtotal: int, bill_discount: int, service: int, tax: int, rounding: int, total: int}
     */
    public static function quote(array $lines, ?string $billType, int $billValue, int $taxRate, int $serviceRate, int $rounding, bool $serviceOnTakeaway = false): array
    {
        $subtotal = array_sum(array_map(fn ($l) => $l['amount'] - $l['discount'], $lines));
        $billDiscount = self::lineDiscount($subtotal, $billType, $billValue);
        $after = $subtotal - $billDiscount;
        // Takeaway lines carry no service (setting service_on_takeaway off); the bill discount is spread pro rata over the service base.
        $dineSub = array_sum(array_map(fn ($l) => $serviceOnTakeaway || empty($l['takeaway']) ? $l['amount'] - $l['discount'] : 0, $lines));
        // shortcut: $after * $dineSub overflows int64 above ~Rp 3 billion per bill, upgrade to bcmath if bills ever get that large.
        $serviceBase = $subtotal > 0 ? intdiv($after * $dineSub, $subtotal) : 0;
        $service = intdiv($serviceBase * $serviceRate, 100);
        $tax = intdiv(($after + $service) * $taxRate, 100);
        $raw = $after + $service + $tax;
        $total = max(0, $rounding > 1 ? intdiv($raw + intdiv($rounding, 2), $rounding) * $rounding : $raw);

        return ['subtotal' => $subtotal, 'bill_discount' => $billDiscount, 'service' => $service, 'tax' => $tax, 'rounding' => $total - $raw, 'total' => $total];
    }
}
