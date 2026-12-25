<?php

namespace App\Http\Controllers;

use App\Http\Requests\PayRequest;
use App\Http\Requests\ShareRequest;
use App\Models\Bill;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Payments; the rules (shift, discounts, idempotency, takeaway release) live in PaymentService. */
class PaymentController extends Controller
{
    public function store(PayRequest $request, Bill $bill): RedirectResponse
    {
        $p = PaymentService::pay($bill, array_map('intval', $request->validated('line_ids')), $request->lineDiscounts(), $request->billDiscount(),
            (int) $request->validated('received'), $request->validated('idempotency_key'), $request->user(), $request->split(), $request->validated('method') ?? 'cash');

        if ($request->split()) {
            return $this->staysInSplit($bill, $p);
        }
        if ($bill->type === 'takeaway') {
            // Stay on /pos: the page opens the pickup dialog, whose Print receipt opens the receipt with ?print=1.
            Inertia::flash('paid_takeaway', ['payment_id' => $p->id, 'pickup' => $p->bill->pickup_number, 'name' => $bill->guest_name, 'items' => (int) $p->lines()->sum('qty'), 'total' => $p->total, 'change' => $p->change, 'method' => DB::table('payment_methods')->where('id', $p->payment_method_id)->value('name')]);
            Inertia::flash('kitchen_orders', $bill->orders()->whereNotIn('status', ['rejected', 'voided'])->pluck('id')); // a takeaway reaches the kitchen when it is paid

            return back();
        }

        $change = $p->change > 0 ? ' · change Rp '.number_format($p->change, 0, ',', '.') : '';
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Paid Rp '.number_format($p->total, 0, ',', '.').$change]);

        return redirect()->route('payments.receipt', [$p, 'print' => 'auto']); // the receipt page prints itself, unless this device turned that off
    }

    /** One equal share of a dine-in bill; the dialog stays open between guests. */
    public function share(ShareRequest $request, Bill $bill): RedirectResponse
    {
        $p = PaymentService::payShare($bill, (int) $request->validated('parts'), (int) $request->validated('received'), $request->validated('idempotency_key'), $request->user(), $request->validated('name'));

        return $this->staysInSplit($bill, $p);
    }

    /** No redirect between guests: the dialog reads this flash, shows who has paid and links each receipt. */
    private function staysInSplit(Bill $bill, Payment $p): RedirectResponse
    {
        Inertia::flash('split_paid', ['payment_id' => $p->id, 'guest' => $p->guest_no, 'name' => $p->guest_name, 'total' => $p->total, 'change' => $p->change, 'method' => DB::table('payment_methods')->where('id', $p->payment_method_id)->value('name'), 'closed' => ($b = $bill->fresh())->status === 'paid', 'closed_at' => $b->closed_at?->toIso8601String()]);

        return back();
    }

    /** Cancel a paid takeaway before the kitchen starts; the money goes back in cash (out of the open shift) or by transfer. */
    public function refund(Request $request, Payment $payment): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:200'],
            'approver_username' => ['required', 'string'],
            'approver_pin' => ['required', 'digits:6'],
            'refund_method' => ['nullable', 'in:cash,transfer'],
        ]);
        // A non-cash payment needs the choice; a cash-paid one is always paid back in cash.
        if (! DB::table('payment_methods')->where('id', $payment->payment_method_id)->value('is_cash') && ! isset($data['refund_method'])) {
            throw ValidationException::withMessages(['refund_method' => 'Choose how to pay it back']);
        }
        // PIN first (counted and locked like sign in), then the permission: cancelTakeaway trusts the approver it gets.
        $approver = User::attemptPin($data['approver_username'], $data['approver_pin'], 'approver_pin', 'Approver PIN is incorrect', approver: true);
        abort_unless($approver->is_active && $approver->can('pos.approve_refund'), 403, 'This user cannot approve refunds');
        PaymentService::cancelTakeaway($payment, $data['reason'], $request->user(), $approver, ($data['refund_method'] ?? 'cash') === 'cash'); // a cash payment always pays back in cash

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Order cancelled · refund Rp '.number_format($payment->total, 0, ',', '.')]);

        return back();
    }
}
