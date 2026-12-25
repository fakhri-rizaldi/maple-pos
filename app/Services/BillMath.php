<?php

namespace App\Services;

use App\Models\Setting;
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

    /** Tax added on top of the prices: all of the tax before tax; with tax included, only the PPN on the service. Works on a quote or a stored payment's figures. */
    public static function addedTax(array $q): int
    {
        return $q['total'] - $q['rounding'] - $q['subtotal'] + $q['bill_discount'] - $q['service'];
    }

    /** A menu price as the outlet's revenue: with tax included, less the PPN inside it (split as quote() splits a bill); before tax, the price itself. Margins, net and HPP% use this. */
    public static function beforeTax(int $price, int $taxRate, bool $taxIncluded): int
    {
        return $taxIncluded ? $price - intdiv($price * $taxRate, 100 + $taxRate) : $price;
    }

    /** beforeTax() with the outlet's current settings. */
    public static function revenue(int $price): int
    {
        return self::beforeTax($price, (int) Setting::get('tax_rate'), (bool) Setting::get('tax_included'));
    }

    /**
     * Σ(amount − discount) → − bill discount → + service (not on takeaway lines unless $serviceOnTakeaway) → + tax on (that + service) → round half up to $rounding.
     * $taxIncluded: menu prices already hold the tax, so `tax` is the tax inside the goods (after × rate ÷ (100 + rate)) and is not added to the total;
     * service is then charged on the goods before tax. $serviceTaxed off: the service carries no tax. The defaults (false, true) are the original rule.
     *
     * @param  list<array{amount: int, discount: int, takeaway?: bool}>  $lines
     * @return array{subtotal: int, bill_discount: int, service: int, tax: int, rounding: int, total: int}
     */
    public static function quote(array $lines, ?string $billType, int $billValue, int $taxRate, int $serviceRate, int $rounding, bool $serviceOnTakeaway = false, bool $taxIncluded = false, bool $serviceTaxed = true): array
    {
        $subtotal = array_sum(array_map(fn ($l) => $l['amount'] - $l['discount'], $lines));
        $billDiscount = self::lineDiscount($subtotal, $billType, $billValue);
        $after = $subtotal - $billDiscount;
        // Tax already inside what the guest pays for the goods (after every discount); 0 when prices are before tax.
        $goodsTax = $taxIncluded ? intdiv($after * $taxRate, 100 + $taxRate) : 0;
        // Takeaway lines carry no service (setting service_on_takeaway off); the bill discount is spread pro rata over the service base.
        $dineSub = array_sum(array_map(fn ($l) => $serviceOnTakeaway || empty($l['takeaway']) ? $l['amount'] - $l['discount'] : 0, $lines));
        // shortcut: ($after - $goodsTax) * $dineSub overflows int64 above ~Rp 3 billion per bill, upgrade to bcmath if bills ever get that large.
        $serviceBase = $subtotal > 0 ? intdiv(($after - $goodsTax) * $dineSub, $subtotal) : 0;
        $service = intdiv($serviceBase * $serviceRate, 100);
        $tax = match (true) {
            $taxIncluded => $goodsTax + ($serviceTaxed ? intdiv($service * $taxRate, 100) : 0),
            $serviceTaxed => intdiv(($after + $service) * $taxRate, 100),
            default => intdiv($after * $taxRate, 100),
        };
        $raw = $after + $service + $tax - $goodsTax;
        $total = max(0, $rounding > 1 ? intdiv($raw + intdiv($rounding, 2), $rounding) * $rounding : $raw);

        return ['subtotal' => $subtotal, 'bill_discount' => $billDiscount, 'service' => $service, 'tax' => $tax, 'rounding' => $total - $raw, 'total' => $total];
    }
}
