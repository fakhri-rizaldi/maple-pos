<?php

namespace App\Http\Controllers;

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\PurchaseUnit;
use App\Models\Supplier;
use App\Services\Audit;
use App\Services\BusinessDay;
use App\Services\Numbers;
use App\Services\Restock;
use App\Services\StockLedger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class GoodsReceiptController extends Controller
{
    private const MAX_MONEY = 2_000_000_000; // goods_receipts.total and line_total are int4

    public function index(Request $request): Response
    {
        $monthStart = BusinessDay::date()->startOfMonth()->toDateString();
        $month = GoodsReceipt::where('status', 'posted')->where('received_on', '>=', $monthStart);
        $topSupplier = (clone $month)->whereNotNull('supplier_id')->select('supplier_id')->groupBy('supplier_id')->orderByRaw('count(*) desc')->value('supplier_id');
        // A line counts when its price beats the previous posted price of the same purchase unit.
        $priceIncreases = DB::selectOne(
            "select count(*) as n from (
                select l.price, g.received_on, lag(l.price) over (partition by l.purchase_unit_id order by g.posted_at, l.id) as prev
                from goods_receipt_lines l join goods_receipts g on g.id = l.goods_receipt_id where g.status = 'posted'
             ) x where prev is not null and price > prev and received_on >= ?",
            [$monthStart],
        )->n;

        return Inertia::render('goods-receipts/index', [
            // shortcut: loads every receipt for client-side tabs/filter; paginate once there are thousands.
            'receipts' => GoodsReceipt::with('supplier:id,name')->withCount('lines')->orderByDesc('number')->get()->map(fn (GoodsReceipt $gr) => [
                'id' => $gr->id,
                'number' => $gr->number,
                'received_on' => $gr->received_on->toDateString(),
                'at' => ($gr->posted_at ?? $gr->created_at)->toIso8601String(),
                'supplier_id' => $gr->supplier_id,
                'supplier' => $gr->supplier?->name,
                'store_name' => $gr->store_name,
                'items' => $gr->lines_count,
                'total' => $gr->total,
                'status' => $gr->status,
            ]),
            'today' => BusinessDay::date()->toDateString(),
            'restock' => $request->user()->can('stock.receive') ? Restock::suggestions(withStock: $request->user()->can('stock.history')) : [],
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'stats' => [
                'received' => (int) (clone $month)->sum('total'),
                'receipts' => (clone $month)->count(),
                'suppliers' => (clone $month)->distinct()->count('supplier_id'),
                'top_supplier' => $topSupplier ? Supplier::find($topSupplier)?->name : null,
                'price_increases' => (int) $priceIncreases,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $gr = GoodsReceipt::create([
            'number' => sprintf('GR-%04d', Numbers::next('goods_receipt', '2000-01-01')),
            'received_on' => BusinessDay::date()->toDateString(),
            'user_id' => $request->user()->id,
        ]);
        Audit::log('goods_receipt.created', $gr);

        return to_route('goods-receipts.show', $gr);
    }

    public function show(Request $request, GoodsReceipt $goodsReceipt): Response
    {
        $gr = $goodsReceipt->load('user:id,name', 'lines');
        // The form sends its unsaved lines on a partial reload to get a server-side preview.
        $lines = $gr->status === 'draft' && is_array($request->query('lines'))
            ? $request->query('lines')
            : $gr->lines->map->only('ingredient_id', 'purchase_unit_id', 'qty', 'price')->all();
        $draft = $gr->status === 'draft';
        $discount = $draft && $request->query('discount') !== null ? (int) $request->query('discount') : $gr->discount;

        return Inertia::render('goods-receipts/edit', [
            'receipt' => $gr->only('id', 'number', 'supplier_id', 'store_name', 'supplier_note_no', 'status', 'total', 'discount') + [
                'photo_url' => $gr->photo_path ? Storage::disk('public')->url($gr->photo_path) : null,
                'received_on' => $gr->received_on->toDateString(),
                'created_at' => $gr->created_at->toIso8601String(),
                'posted_at' => $gr->posted_at?->toIso8601String(),
                'user' => $gr->user->name,
            ],
            // The average cost before/after a typed quantity gives the stock away (solve for it), so only those who may see stock get it.
            'lines' => collect($this->preview($lines, $draft, $discount))->map(fn ($r) => $request->user()->can('stock.history') ? $r : ['avg_before' => null, 'avg_after' => null] + $r)->all(),
            'can_add_unit' => $request->user()->can('master.ingredients'),
            'suppliers' => Supplier::where('is_active', true)->orWhere('id', $gr->supplier_id)->orderBy('name')->get(['id', 'name']),
            'ingredients' => Ingredient::with('baseUnit:id,symbol', 'purchaseUnits:id,ingredient_id,name,contains_qty,last_price')
                ->where('is_active', true)->orderBy('name')->get()
                ->map(fn (Ingredient $i) => [
                    'id' => $i->id,
                    'name' => $i->name,
                    'unit' => $i->baseUnit->symbol,
                    'purchase_units' => $i->purchaseUnits->map->only('id', 'name', 'contains_qty'),
                ]),
        ]);
    }

    public function update(Request $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        $data = $this->validated($request, $goodsReceipt, posting: false);
        DB::transaction(function () use ($goodsReceipt, $data) {
            $gr = GoodsReceipt::lockForUpdate()->findOrFail($goodsReceipt->id);
            $this->ensureDraft($gr);
            $this->save($gr, $data);
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Draft saved']);

        return back();
    }

    public function post(Request $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        $data = $this->validated($request, $goodsReceipt, posting: true);
        $posted = DB::transaction(function () use ($goodsReceipt, $data, $request) {
            // The lock serialises double submits: the second one waits, then sees the receipt already posted.
            $gr = GoodsReceipt::lockForUpdate()->findOrFail($goodsReceipt->id);
            if ($gr->status === 'posted' && $gr->idempotency_key === $data['idempotency_key']) {
                return null; // a retry of the post that already went through: return its result, write nothing
            }
            $this->ensureDraft($gr);
            $this->save($gr, $data);
            $gr->forceFill(['idempotency_key' => $data['idempotency_key']])->save();
            StockLedger::receive($gr);
            // Bought and paid at the shop: never a supplier payable.
            $gr->supplier_id === null && $gr->forceFill(['paid_at' => now(), 'paid_by' => $request->user()->id])->save();

            return $gr;
        });

        if ($posted) {
            Audit::log('goods_receipt.posted', $posted, ['number' => $posted->number, 'total' => $posted->total, 'lines' => count($data['lines'])]);
            Inertia::flash('toast', ['type' => 'success', 'message' => "{$posted->number} posted · stock updated"]);
        }

        return to_route('goods-receipts.show', $goodsReceipt);
    }

    /** Photo of the supplier's note: allowed on posted receipts too (notes arrive late) and never touches amounts. */
    public function photo(Request $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        $request->validate(['photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048']]);
        $new = $request->file('photo')->store('goods-receipts', 'public');
        $old = $goodsReceipt->photo_path;
        try {
            $goodsReceipt->forceFill(['photo_path' => $new])->save();
        } catch (Throwable $e) {
            Storage::disk('public')->delete($new);
            throw $e;
        }
        $old && Storage::disk('public')->delete($old);
        Audit::log('goods_receipt.photo', $goodsReceipt, ['number' => $goodsReceipt->number]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Photo of note saved']);

        return back();
    }

    private function ensureDraft(GoodsReceipt $gr): void
    {
        if ($gr->status !== 'draft') {
            throw ValidationException::withMessages(['receipt' => 'Posted receipts cannot be changed']);
        }
    }

    private function validated(Request $request, GoodsReceipt $gr, bool $posting): array
    {
        $other = $request->input('supplier_id') === 'other';
        $validator = validator($request->all(), [
            'supplier_id' => $other ? ['required', 'in:other'] : [$posting ? 'required' : 'nullable', Rule::exists('suppliers', 'id')->where('is_active', true)],
            'store_name' => $other ? [$posting ? 'required' : 'nullable', 'string', 'max:100'] : ['nullable'],
            'received_on' => ['required', 'date'],
            'supplier_note_no' => ['nullable', 'string', 'max:100'],
            'discount' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_MONEY],
            'lines' => [$posting ? 'required' : 'present', 'array', 'max:200'],
            'lines.*.ingredient_id' => ['required', 'integer', Rule::exists('ingredients', 'id')->where('is_active', true)],
            'lines.*.purchase_unit_id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'lines.*.price' => ['required', 'integer', 'min:0', 'max:'.self::MAX_MONEY],
        ] + ($posting ? ['idempotency_key' => ['required', 'uuid', Rule::unique('goods_receipts')->ignore($gr->id)]] : []), [
            'store_name.required' => 'Enter the store name.',
            'lines.required' => 'Add at least one line.',
            'lines.*.ingredient_id' => 'Line :position: pick an ingredient.',
            'lines.*.purchase_unit_id' => 'Line :position: pick a purchase unit.',
            'lines.*.qty' => 'Line :position: enter a quantity above 0.',
            'lines.*.price' => 'Line :position: enter the price.',
        ]);

        $validator->after(function (Validator $v) {
            $lines = $v->getData()['lines'] ?? [];
            if (! is_array($lines) || $v->errors()->isNotEmpty()) {
                return;
            }
            $units = PurchaseUnit::whereIn('id', array_column($lines, 'purchase_unit_id'))->get()->keyBy('id');
            $total = 0;
            foreach ($lines as $n => $line) {
                $unit = $units[$line['purchase_unit_id']] ?? null;
                if (! $unit || $unit->ingredient_id !== (int) $line['ingredient_id']) {
                    $v->errors()->add("lines.$n.purchase_unit_id", 'Line '.($n + 1).': pick a purchase unit of this ingredient.');
                } elseif (round($line['qty'] * $line['price']) > self::MAX_MONEY || $line['qty'] * $unit->contains_qty >= 1e11) {
                    $v->errors()->add("lines.$n.qty", 'Line '.($n + 1).': quantity is too large.');
                } elseif (round(round((float) $line['qty'], 3) * $unit->contains_qty, 3) < 0.001) {
                    // Same rounding as save(): a line that adds nothing would break the average cost.
                    $v->errors()->add("lines.$n.qty", 'Line '.($n + 1).': quantity is too small.');
                }
                $total += round(round((float) $line['qty'], 3) * $line['price']);
            }
            if ((int) ($v->getData()['discount'] ?? 0) > $total) {
                $v->errors()->add('discount', 'The discount cannot be more than the subtotal.');
            }
            if ($total > self::MAX_MONEY) {
                $v->errors()->add('lines', 'The receipt total is too large.');
            }
        });

        return $validator->validate();
    }

    /** Totals and base quantities always come from the database, never from the request. */
    private function save(GoodsReceipt $gr, array $data): void
    {
        $units = PurchaseUnit::whereIn('id', array_column($data['lines'], 'purchase_unit_id'))->get()->keyBy('id');
        $gr->lines()->delete();
        $total = 0;
        foreach ($data['lines'] as $line) {
            $qty = round((float) $line['qty'], 3);
            $lineTotal = (int) round($qty * $line['price']);
            $total += $lineTotal;
            $gr->lines()->create([
                'ingredient_id' => $line['ingredient_id'],
                'purchase_unit_id' => $line['purchase_unit_id'],
                'qty' => $qty,
                'price' => $line['price'],
                'line_total' => $lineTotal,
                'base_qty' => round($qty * $units[$line['purchase_unit_id']]->contains_qty, 3),
            ]);
        }
        $other = ($data['supplier_id'] ?? null) === 'other';
        $gr->fill(collect($data)->only('received_on', 'supplier_note_no')->all() + [
            'supplier_id' => $other ? null : ($data['supplier_id'] ?? null),
            'store_name' => $other ? trim((string) ($data['store_name'] ?? '')) : null,
        ]);
        $discount = (int) ($data['discount'] ?? 0);
        $gr->forceFill(['discount' => $discount, 'total' => $total - $discount])->save();
    }

    /**
     * Line totals, base quantity added, average cost after and price change vs the last purchase.
     * Lines of the same ingredient chain, as StockLedger::receive applies them one after another.
     */
    private function preview(array $lines, bool $draft, int $discount = 0): array
    {
        $units = PurchaseUnit::with('ingredient.baseUnit')->whereIn('id', collect($lines)->pluck('purchase_unit_id')->filter(fn ($id) => is_numeric($id)))->get()->keyBy('id');
        $state = [];
        // Same spread as StockLedger::receive, so the preview shows the cost the post will book.
        $totals = collect($lines)->values()->map(fn ($l) => is_array($l) && is_numeric($l['qty'] ?? null) && is_numeric($l['price'] ?? null) ? (int) round(round((float) $l['qty'], 3) * (int) $l['price']) : 0)->all();
        $shares = array_fill(0, count($totals), 0);
        if ($draft) {
            // Spread in posting order (ingredient id, then entry order) so tie-breaks match StockLedger::receive.
            $order = array_keys($totals);
            usort($order, fn ($a, $b) => [(int) ($lines[$a]['ingredient_id'] ?? 0), $a] <=> [(int) ($lines[$b]['ingredient_id'] ?? 0), $b]);
            foreach (StockLedger::spreadDiscount(array_map(fn ($k) => $totals[$k], $order), max(0, min($discount, array_sum($totals)))) as $pos => $share) {
                $shares[$order[$pos]] = $share;
            }
        }

        return collect($lines)->values()->map(function ($line, $n) use ($units, $draft, &$state, $shares) {
            $line = is_array($line) ? $line : [];
            $unit = $units[$line['purchase_unit_id'] ?? null] ?? null;
            $qty = is_numeric($line['qty'] ?? null) ? round((float) $line['qty'], 3) : 0.0;
            $price = is_numeric($line['price'] ?? null) ? (int) $line['price'] : 0;
            $row = [
                'ingredient_id' => is_numeric($line['ingredient_id'] ?? null) ? (int) $line['ingredient_id'] : null,
                'purchase_unit_id' => $unit?->id,
                'qty' => $qty,
                'price' => $price,
                'line_total' => (int) round($qty * $price),
                'base_qty' => null, 'unit' => null, 'avg_before' => null, 'avg_after' => null, 'last_price' => null, 'price_change_pct' => null,
            ];
            if (! $unit || $unit->ingredient_id !== $row['ingredient_id']) {
                return $row;
            }
            $i = $unit->ingredient;
            $row['base_qty'] = round($qty * $unit->contains_qty, 3);
            $row['unit'] = $i->baseUnit->symbol;
            if (! $draft) {
                return $row; // posted: the stock and last price already include this receipt
            }
            [$stock, $avg] = $state[$i->id] ??= [$i->stock_qty, $i->avg_cost];
            $row['avg_before'] = $avg;
            $net = $row['line_total'] - $shares[$n];
            if ($row['base_qty'] > 0) {
                $row['avg_after'] = StockLedger::averageAfter($stock, $avg, $net, $row['base_qty']);
                $state[$i->id] = [round($stock + $row['base_qty'], 3), $row['avg_after']];
            }
            $row['last_price'] = $unit->last_price;
            if ($unit->last_price) {
                $paid = $shares[$n] && $qty > 0 ? $net / $qty : $price; // discounted unit price
                $row['price_change_pct'] = (int) round(($paid - $unit->last_price) / $unit->last_price * 100);
            }

            return $row;
        })->all();
    }
}
