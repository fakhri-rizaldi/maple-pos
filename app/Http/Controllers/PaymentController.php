<?php

namespace App\Http\Controllers;

use App\Http\Requests\PayRequest;
use App\Models\Bill;
use App\Services\PaymentService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** Payments; the rules (shift, discounts, idempotency, takeaway release) live in PaymentService. */
class PaymentController extends Controller
{
    public function store(PayRequest $request, Bill $bill): RedirectResponse
    {
        $p = PaymentService::pay($bill, array_map('intval', $request->validated('line_ids')), $request->lineDiscounts(), $request->billDiscount(),
            (int) $request->validated('received'), $request->validated('idempotency_key'), $request->user());

        $change = $p->change > 0 ? ' · change '.'Rp '.number_format($p->change, 0, ',', '.') : '';
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Paid Rp '.number_format($p->total, 0, ',', '.').$change.($bill->type === 'takeaway' ? " · pickup {$p->bill->pickup_number}" : '')]);

        return back();
    }
}
