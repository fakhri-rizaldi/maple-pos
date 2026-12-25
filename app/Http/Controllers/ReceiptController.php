<?php

namespace App\Http\Controllers;

use App\Models\OrderLine;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Services\Customers;
use App\Services\ReceiptOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/** Printable receipt of one payment; every figure is the stored payment, never recomputed. */
class ReceiptController extends Controller
{
    public function __invoke(Request $request, Payment $payment): Response|JsonResponse
    {
        $bill = $payment->bill->load('diningTable', 'orders');
        $equal = $bill->split_mode === 'equal';
        $lines = $equal ? collect() : $payment->lines()->with('order:id,number')->orderBy('id')->get(); // an equal share is not a set of items: one line stands for it
        $label = $payment->guest_no ? " · Guest {$payment->guest_no}/{$bill->split_parts}" : '';
        $logo = Setting::get('logo_path');

        $props = [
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
                'guest_name' => $bill->guest_name.$label,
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
                'refunded' => $payment->refunded_at !== null,
                'method' => DB::table('payment_methods')->where('id', $payment->payment_method_id)->value('name'),
                'is_cash' => (bool) DB::table('payment_methods')->where('id', $payment->payment_method_id)->value('is_cash'),
            ],
            // Same rule as PaymentService::cancelTakeaway; the server checks again on submit.
            'can_cancel' => $bill->type === 'takeaway' && $payment->refunded_at === null && $bill->status === 'paid'
                && $bill->orders->whereNotIn('status', ['rejected', 'voided'])->every(fn ($o) => $o->status === 'pending'),
        ];

        // JSON: the POS prints straight after a payment without opening this page (lib/printer.ts).
        return $request->wantsJson() ? response()->json($props) : Inertia::render('receipts/show', $props);
    }
}
