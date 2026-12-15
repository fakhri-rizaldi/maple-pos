<?php

namespace App\Http\Controllers;

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\ParameterValue;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Services\BusinessDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Read-only ledger view; corrections go through Stock Opname. */
class StockHistoryController extends Controller
{
    private const TABS = [
        'in' => ['goods_receipt', 'return_void'],
        'sales' => ['sale'],
        'waste' => ['waste_void', 'waste_spoiled'],
        'adjustments' => ['adjustment'],
    ];

    public function __invoke(Request $request): Response
    {
        $filters = $request->validate([
            'type' => ['nullable', 'in:all,'.implode(',', array_keys(self::TABS))],
            'ingredient_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]) + ['type' => 'all', 'ingredient_id' => null];
        $filters['from'] ??= BusinessDay::date()->startOfMonth()->toDateString();
        $filters['to'] ??= BusinessDay::date()->toDateString();

        // A business day runs from the day-start time (04:00 Asia/Jakarta) to the same time next day.
        $start = fn (string $date) => CarbonImmutable::parse($date, 'Asia/Jakarta')->setTimeFromTimeString(Setting::get('business_day_start'));
        $from = $start($filters['from']);
        $to = $start($filters['to'])->addDay();
        $base = StockMovement::query()
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->when($filters['ingredient_id'], fn ($q, $id) => $q->where('ingredient_id', $id));

        $sums = (clone $base)->selectRaw('type, sum(qty_change * unit_cost) as value, count(distinct reference_id) as refs, count(*) as n')
            ->groupBy('type')->get()->keyBy('type');

        $movements = (clone $base)
            ->when($filters['type'] !== 'all', fn ($q) => $q->whereIn('type', self::TABS[$filters['type']]))
            ->with(['ingredient.baseUnit:id,symbol', 'user:id,name', 'reference' => fn (MorphTo $m) => $m->morphWith([GoodsReceipt::class => ['supplier:id,name']])])
            ->latest('id')->paginate(8)->withQueryString()
            ->through(fn (StockMovement $m) => [
                'id' => $m->id,
                'created_at' => $m->created_at->toIso8601String(),
                'ingredient' => $m->ingredient->name,
                'unit' => $m->ingredient->baseUnit->symbol,
                'type' => $m->type,
                'reference' => $m->reference instanceof GoodsReceipt
                    ? trim("{$m->reference->number} · {$m->reference->supplier?->name}", ' ·')
                    : $m->note,
                'reference_url' => $m->reference instanceof GoodsReceipt ? route('goods-receipts.show', $m->reference, absolute: false) : null,
                'qty_change' => $m->qty_change,
                'balance_after' => $m->balance_after,
                'value' => (int) round($m->qty_change * $m->unit_cost),
                'user' => $m->user?->name,
            ]);

        // The newest adjustment names the count it came from (note) for the Adjustments card.
        $adjusted = (clone $base)->where('type', 'adjustment')->latest('id')->first(['note', 'created_at']);

        return Inertia::render('stock/history', [
            'today' => BusinessDay::date()->toDateString(),
            'movements' => $movements,
            'filters' => $filters,
            'ingredients' => Ingredient::orderBy('name')->get(['id', 'name']),
            'waste' => $request->user()->can('stock.waste') ? [
                'ingredients' => Ingredient::where('is_active', true)->orderBy('name')->get(['id', 'name', 'base_unit_id', 'stock_qty']),
                'units' => Unit::where('is_active', true)->orderBy('factor')->get(['id', 'symbol', 'type', 'factor']),
                'reasons' => ParameterValue::options('waste_reason'),
            ] : null,
            'stats' => collect(['goods_receipt', 'sale', 'waste_void', 'waste_spoiled', 'adjustment'])->mapWithKeys(fn ($t) => [$t => [
                'value' => (int) round($sums[$t]->value ?? 0),
                'refs' => (int) ($sums[$t]->refs ?? 0),
                'count' => (int) ($sums[$t]->n ?? 0),
            ] + ($t === 'adjustment' ? ['latest' => $adjusted ? ['note' => $adjusted->note, 'at' => $adjusted->created_at->toIso8601String()] : null] : [])]),
        ]);
    }
}
