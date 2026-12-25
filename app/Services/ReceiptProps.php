<?php

namespace App\Services;

use App\Models\OrderLine;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** What one payment's receipt shows; every figure is the stored payment, never recomputed. */
class ReceiptProps
{
    public static function of(Payment $payment): array
    {
        $bill = $payment->bill->load('diningTable', 'orders');
        $equal = $bill->split_mode === 'equal';
        $lines = $equal ? collect() : $payment->lines()->with('order:id,number')->orderBy('id')->get(); // an equal share is not a set of items: one line stands for it
        $of = "{$payment->guest_no}/{$bill->split_parts}";
        $guest = match (true) {
            ! $payment->guest_no => $bill->guest_name,
            $payment->guest_name !== null => "{$payment->guest_name} ({$of}) · bill {$bill->guest_name}",
            default => "{$bill->guest_name} · Guest {$of}",
        };
        $logo = Setting::get('logo_path');

        return [
            'outlet' => [
                'name' => Setting::get('outlet_name'),
                'address' => Setting::get('outlet_address'),
                'phone' => Setting::get('outlet_phone'),
                'whatsapp' => Customers::format(Setting::get('outlet_whatsapp')) ?? '',
                'instagram' => Setting::get('outlet_instagram'),
                'logo_url' => $logo ? Storage::disk('public')->url($logo) : null,
            ],
            'paper_width' => (int) Setting::get('paper_width'),
            'footer' => Setting::get('receipt_footer'),
            'options' => ReceiptOptions::forReceipt($bill),
            'receipt' => [
                'id' => $payment->id,
                'bill_number' => $bill->number,
                'orders' => $equal ? $bill->orders->whereNotIn('status', ['rejected', 'voided'])->pluck('number')->values() : $lines->pluck('order.number')->unique()->values(),
                'date' => $payment->created_at->setTimezone('Asia/Jakarta')->format('d M Y · H:i'),
                'cashier' => User::whereKey($payment->user_id)->value('name'),
                'table' => $bill->diningTable?->name,
                'guest_name' => $guest,
                'pickup_number' => $bill->pickup_number,
                'lines' => $equal ? [['name' => "Equal share {$payment->guest_no} of {$bill->split_parts}", 'qty' => 1, 'unit_price' => $payment->subtotal, 'options' => [], 'note' => null, 'discount' => 0, 'total' => $payment->subtotal]] : $lines->map(fn (OrderLine $l) => [
                    ...$l->only('name', 'qty', 'unit_price', 'takeaway', 'bundle_group', 'bundle_name', 'bundle_units'),
                    'options' => array_column($l->options, 'choice'),
                    'note' => $l->note,
                    'discount' => (int) $l->discount_amount,
                    'total' => $l->qty * $l->unit_price - (int) $l->discount_amount,
                ]),
                ...$payment->only('subtotal', 'service', 'tax', 'rounding', 'total', 'received', 'change'),
                'bill_discount' => $payment->bill_discount_amount,
                // Prices held the tax: "PPN 11% included" is inside the prices; only the PPN on the service (service_tax) was added to the total.
                // The rate is the one the payment was priced at; payments from before R16 have none (and never held the tax).
                'tax_included' => (bool) $payment->tax_included,
                'tax_rate' => $payment->tax_rate,
                'service_tax' => $payment->tax_included ? BillMath::addedTax(['bill_discount' => $payment->bill_discount_amount, ...$payment->only('total', 'rounding', 'subtotal', 'service')]) : 0,
                'refunded' => $payment->refunded_at !== null,
                'method' => DB::table('payment_methods')->where('id', $payment->payment_method_id)->value('name'),
                'is_cash' => (bool) DB::table('payment_methods')->where('id', $payment->payment_method_id)->value('is_cash'),
            ],
        ];
    }
}
