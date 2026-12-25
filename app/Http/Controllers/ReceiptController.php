<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\ReceiptProps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Printable receipt of one payment. */
class ReceiptController extends Controller
{
    public function __invoke(Request $request, Payment $payment): Response|JsonResponse
    {
        $props = ReceiptProps::of($payment);
        $bill = $payment->bill;
        // Same rule as PaymentService::cancelTakeaway; the server checks again on submit.
        $props['can_cancel'] = $bill->type === 'takeaway' && $payment->refunded_at === null && $bill->status === 'paid'
            && $bill->orders->whereNotIn('status', ['rejected', 'voided'])->every(fn ($o) => $o->status === 'pending');

        // JSON: the POS prints straight after a payment without opening this page (lib/printer.ts).
        return $request->wantsJson() ? response()->json($props) : Inertia::render('receipts/show', $props);
    }
}
