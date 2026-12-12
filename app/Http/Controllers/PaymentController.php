<?php

namespace App\Http\Controllers;

use App\Http\Requests\PayRequest;
use App\Models\Bill;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

        return redirect()->route('payments.receipt', [$p, 'print' => 1]); // the receipt page prints itself
    }

    /** Cancel a paid takeaway before the kitchen starts; the cash goes back out of the open shift. */
    public function refund(Request $request, Payment $payment): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:200'],
            'approver_username' => ['required', 'string'],
            'approver_pin' => ['required', 'digits:6'],
        ]);
        // PIN first (counted and locked like sign in), then the permission: cancelTakeaway trusts the approver it gets.
        $approver = User::attemptPin($data['approver_username'], $data['approver_pin'], 'approver_pin', 'Approver PIN is incorrect');
        abort_unless($approver->is_active && $approver->can('pos.approve_refund'), 403, 'This user cannot approve refunds');
        PaymentService::cancelTakeaway($payment, $data['reason'], $request->user(), $approver);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Order cancelled · refund Rp '.number_format($payment->total, 0, ',', '.')]);

        return back();
    }
}
