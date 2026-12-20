<?php

namespace App\Http\Controllers;

use App\Models\GoodsReceipt;
use App\Models\ParameterValue;
use App\Models\Supplier;
use App\Services\Audit;
use App\Services\BusinessDay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SupplierController extends Controller
{
    public function index(): Response
    {
        $month = BusinessDay::date()->startOfMonth();
        $monthPosted = GoodsReceipt::where('status', 'posted')->whereBetween('received_on', [$month, $month->endOfMonth()]);
        $other = (clone $monthPosted)->whereNull('supplier_id')->selectRaw('coalesce(sum(total), 0) as total, count(*) as receipts')->first();
        $bought = (clone $monthPosted)->whereNotNull('supplier_id')
            ->groupBy('supplier_id')->selectRaw('supplier_id, sum(total) as total, count(*) as receipts')->get()->keyBy('supplier_id');
        $prices = $this->lastPrices();
        $today = BusinessDay::date()->toDateString();
        $inWeek = BusinessDay::date()->addDays(7)->toDateString();
        $suppliers = Supplier::withCount('ingredients')->with('ingredients:id,supplier_id,category')->orderBy('id')->get();
        // Posted receipts still owed, plus those paid in the last 7 days so a slip can be undone. One query for the list and the card.
        $payables = GoodsReceipt::where('status', 'posted')->whereNotNull('supplier_id')
            ->where(fn ($q) => $q->whereNull('paid_at')->orWhere('paid_at', '>=', now()->subDays(7)))
            ->orderBy('due_on')->orderBy('id')->get(['id', 'number', 'supplier_id', 'received_on', 'due_on', 'total', 'paid_at']);
        // due_on is set when a receipt is posted; received_on only stands in for rows that predate it.
        $payables->each(fn ($r) => $r->due_on ??= $r->received_on);
        $unpaid = $payables->whereNull('paid_at');
        $overdue = $unpaid->filter(fn ($r) => $r->due_on->toDateString() < $today);
        $soon = $unpaid->filter(fn ($r) => $r->due_on->toDateString() >= $today && $r->due_on->toDateString() <= $inWeek);
        $next = $unpaid->first();

        return Inertia::render('suppliers/index', [
            'suppliers' => $suppliers->map(fn (Supplier $s) => [
                ...$s->makeHidden('ingredients')->toArray(),
                // What it supplies, as the categories of its ingredients: the most common first.
                'supplies' => Str::ucfirst(Str::lower($s->ingredients->pluck('category')->filter()->countBy()->sortDesc()->keys()->implode(', '))),
                'since' => $s->created_at->format('M Y'),
                'month_total' => (int) ($bought[$s->id]->total ?? 0),
                'prices' => $prices[$s->id] ?? [],
                'payables' => $payables->where('supplier_id', $s->id)->map(fn ($r) => [
                    'id' => $r->id, 'number' => $r->number, 'total' => $r->total, 'due_on' => $r->due_on?->toDateString(), 'paid_at' => $r->paid_at?->toIso8601String(),
                ])->values(),
            ])->values(),
            'payment_due' => [
                'total' => (int) $unpaid->sum('total'),
                'overdue' => ['count' => $overdue->count(), 'amount' => (int) $overdue->sum('total')],
                'soon' => ['count' => $soon->count(), 'amount' => (int) $soon->sum('total')],
                'next' => $next ? ['supplier' => $suppliers->firstWhere('id', $next->supplier_id)?->name, 'due_on' => $next->due_on?->toDateString()] : null,
            ],
            'other_stores' => ['total' => (int) $other->total, 'receipts' => (int) $other->receipts],
            'term_options' => ParameterValue::options('payment_term'),
            'today' => $today,
            'month_total' => (int) $bought->sum('total'),
            'month_receipts' => (int) $bought->sum('receipts'),
            'price_increases' => $prices->flatten(1)->where('change', '>', 0)->count(),
        ]);
    }

    /**
     * Per supplier, the ingredients it delivered with the last price (the newest posted receipt line) and its change against the
     * purchase before it, measured per base unit so a switch of purchase unit does not read as a price jump. One query, two lines per ingredient.
     */
    private function lastPrices(): Collection
    {
        $lines = DB::select('
            select * from (
                select r.supplier_id, l.ingredient_id, i.name, u.name as unit, l.price, r.received_on, l.line_total / nullif(l.base_qty, 0) as base_cost,
                    row_number() over (partition by r.supplier_id, l.ingredient_id order by r.received_on desc, r.id desc, l.id desc) as rn
                from goods_receipt_lines l
                join goods_receipts r on r.id = l.goods_receipt_id
                join ingredients i on i.id = l.ingredient_id
                join purchase_units u on u.id = l.purchase_unit_id
                where r.status = ? and r.supplier_id is not null
            ) t where rn <= 2 order by supplier_id, ingredient_id, rn', ['posted']);

        return collect($lines)->groupBy('supplier_id')->map(fn (Collection $rows) => $rows->groupBy('ingredient_id')->map(function (Collection $pair) {
            [$last, $before] = [$pair[0], $pair[1] ?? null];

            return [
                'ingredient' => $last->name,
                'price' => (int) $last->price,
                'unit' => $last->unit,
                'bought_on' => $last->received_on,
                'change' => $before && $before->base_cost > 0 ? (int) round(($last->base_cost - $before->base_cost) / $before->base_cost * 100) : null,
            ];
        })->sortBy([['bought_on', 'desc'], ['ingredient', 'asc']])->values());
    }

    public function store(Request $request): RedirectResponse
    {
        $supplier = Supplier::create($this->validated($request));
        Audit::log('supplier.created', $supplier);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Supplier added']);

        return back();
    }

    public function update(Request $request, Supplier $supplier): RedirectResponse
    {
        $supplier->update($this->validated($request, $supplier));
        Audit::log('supplier.updated', $supplier);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Supplier saved']);

        return back();
    }

    public function markPaid(GoodsReceipt $goodsReceipt): RedirectResponse
    {
        abort_unless($goodsReceipt->status === 'posted', 422, 'Only posted receipts are paid.');
        if (! $goodsReceipt->paid_at) {
            $goodsReceipt->forceFill(['paid_at' => now(), 'paid_by' => Auth::id()])->save();
            Audit::log('goods_receipt.paid', $goodsReceipt, ['number' => $goodsReceipt->number, 'total' => $goodsReceipt->total]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$goodsReceipt->number} marked paid"]);

        return back();
    }

    public function undoPaid(GoodsReceipt $goodsReceipt): RedirectResponse
    {
        abort_unless($goodsReceipt->status === 'posted', 422, 'Only posted receipts can be unpaid.');
        abort_if($goodsReceipt->paid_at && $goodsReceipt->paid_at->lt(now()->subDays(7)), 422, 'Payments older than 7 days cannot be undone.');
        if ($goodsReceipt->paid_at) {
            $goodsReceipt->forceFill(['paid_at' => null, 'paid_by' => null])->save();
            Audit::log('goods_receipt.unpaid', $goodsReceipt, ['number' => $goodsReceipt->number]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$goodsReceipt->number} back to unpaid"]);

        return back();
    }

    public function destroy(Supplier $supplier): RedirectResponse
    {
        $supplier->update(['is_active' => false]);
        Audit::log('supplier.deactivated', $supplier);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Supplier deactivated']);

        return back();
    }

    private function validated(Request $request, ?Supplier $supplier = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'payment_terms' => ['nullable', 'string', 'max:255', ParameterValue::rule('payment_term', $supplier?->payment_terms)],
            'lead_time_days' => ['required', 'integer', 'min:0', 'max:60'],
            'delivery_days' => ['present', 'array'],
            'delivery_days.*' => ['distinct', Rule::in(Supplier::DAYS)],
            'note' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['required', 'boolean'],
        ]);
    }
}
