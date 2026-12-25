<?php

namespace App\Services;

use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The Sales Report's figures, shared with the daily summary notice so both always say the same thing. */
class SalesFigures
{
    /** [start, end) of a run of business days. */
    public static function window(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $at = fn (CarbonImmutable $d) => CarbonImmutable::parse($d->toDateString().' '.Setting::get('business_day_start'), 'Asia/Jakarta');

        return [$at($from), $at($to->addDay())];
    }

    /**
     * The PPN inside a payment's prices (Settings > Tax & service charge: Include tax): its tax less the tax added on top (BillMath::addedTax); 0 for prices before tax.
     * Taken off gross here and off net sales in Insights, so neither counts PPN as sales.
     */
    public const GOODS_TAX = 'case when payments.tax_included then payments.tax - (payments.total - payments.rounding - payments.subtotal + payments.bill_discount_amount - payments.service) else 0 end';

    /**
     * gross = subtotal before line discounts, without the PPN inside included prices; total = gross − discounts + service + tax + rounding (every payment, either tax mode);
     * net = total − refunds paid out in the window.
     */
    public static function figures(array $w): array
    {
        $lineDiscounts = DB::table('order_lines')->whereNotNull('payment_id')->groupBy('payment_id')->selectRaw('payment_id, sum(discount_amount) as d, sum(discount_amount) filter (where menu_discount_id is not null) as p');
        $r = DB::table('payments')->join('bills', 'bills.id', '=', 'payments.bill_id')->leftJoinSub($lineDiscounts, 'ld', 'ld.payment_id', '=', 'payments.id')
            ->where('payments.created_at', '>=', $w[0])->where('payments.created_at', '<', $w[1])
            ->selectRaw("coalesce(sum(payments.subtotal + coalesce(ld.d, 0) - ".self::GOODS_TAX."), 0) as gross, coalesce(sum(coalesce(ld.d, 0) + payments.bill_discount_amount), 0) as discounts, coalesce(sum(coalesce(ld.p, 0)), 0) as promo_discounts,
                coalesce(sum(payments.service), 0) as service, coalesce(sum(payments.tax), 0) as tax, coalesce(sum(payments.rounding), 0) as rounding, coalesce(sum(payments.total), 0) as total,
                count(distinct payments.bill_id) as orders, count(distinct payments.bill_id) filter (where bills.type = 'dine_in') as dine_in, count(distinct payments.bill_id) filter (where bills.type = 'takeaway') as takeaway")->first();
        $ref = DB::table('payments')->where('refunded_at', '>=', $w[0])->where('refunded_at', '<', $w[1])->selectRaw('coalesce(sum(total), 0) as amount, count(*) as n')->first();
        $f = array_map('intval', (array) $r);

        return [...$f, 'refunds' => (int) $ref->amount, 'refund_count' => (int) $ref->n, 'net' => $f['total'] - (int) $ref->amount];
    }
}
