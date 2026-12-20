<?php

namespace App\Http\Controllers;

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\Opname;
use App\Models\OrderLine;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Services\BusinessDay;
use App\Services\Csv;
use App\Services\OrderService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Read-only ledger view; corrections go through Stock Opname. */
class StockHistoryController extends Controller
{
    private const TABS = [
        'in' => ['goods_receipt', 'return_void'],
        'sales' => ['sale'],
        'waste' => ['waste_void', 'waste_spoiled'],
        'adjustments' => ['adjustment', 'shared_replace'],
    ];

    /** Just the code of the source document, linked when this user may open it; a spoiled-waste entry has no document, so it shows its reason. */
    private function reference(StockMovement $m, $user): array
    {
        $ref = $m->reference;
        [$text, $url] = match (true) {
            // A restaurant mistake names itself beside the order, so it reads apart from other waste.
            $ref instanceof OrderLine && $ref->order => [$ref->order->number.(str_starts_with((string) $m->note, OrderService::MISTAKE) ? " · {$m->note}" : ''), $user->can('reports.orders') ? '/orders?order='.$ref->order_id : null],
            $ref instanceof GoodsReceipt => [$ref->number, $user->can('stock.receive') ? route('goods-receipts.show', $ref, absolute: false) : null],
            $ref instanceof Opname => [$ref->number, $user->can('stock.opname') || $user->can('stock.opname_approve') ? route('stock-opname.show', $ref, absolute: false) : null],
            default => [$m->waste_reason ?? $m->note, null],
        };

        return ['reference' => $text, 'reference_url' => $url];
    }

    /** Validated filters and the ledger query they select (shared by the page and the CSV export). */
    private function resolve(Request $request): array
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

        return [$filters, $base];
    }

    /** CSV of every movement matching the current filters. */
    public function export(Request $request): StreamedResponse
    {
        [$filters, $base] = $this->resolve($request);
        $user = $request->user();

        return Csv::download("stock-history-{$filters['from']}_{$filters['to']}.csv", function (callable $write) use ($filters, $base, $user) {
            $num = fn ($q) => rtrim(rtrim(number_format((float) $q, 6, '.', ''), '0'), '.'); // plain decimals, never 1.0E-5
            $write(['Date', 'Time', 'Ingredient', 'Unit', 'Type', 'Reference', 'Qty change', 'Balance after', 'Value (Rp)', 'User']);
            $base->when($filters['type'] !== 'all', fn ($q) => $q->whereIn('type', self::TABS[$filters['type']]))
                ->with(['ingredient.baseUnit:id,symbol', 'user:id,name', 'reference' => fn (MorphTo $m) => $m->morphWith([OrderLine::class => ['order:id,number']])])
                ->lazyByIdDesc(500)->each(function (StockMovement $m) use ($write, $user, $num) {
                    $at = $m->created_at->setTimezone('Asia/Jakarta');
                    $write([$at->format('Y-m-d'), $at->format('H:i'), $m->ingredient->name, $m->ingredient->baseUnit->symbol, $m->type, $this->reference($m, $user)['reference'],
                        $num($m->qty_change), $num($m->balance_after), (int) round($m->qty_change * $m->unit_cost), $m->user?->name]);
                });
        });
    }

    public function __invoke(Request $request): Response
    {
        [$filters, $base] = $this->resolve($request);

        $sums = (clone $base)->selectRaw('type, sum(qty_change * unit_cost) as value, count(distinct reference_id) as refs, count(*) as n')
            ->groupBy('type')->get()->keyBy('type');

        $movements = (clone $base)
            ->when($filters['type'] !== 'all', fn ($q) => $q->whereIn('type', self::TABS[$filters['type']]))
            ->with(['ingredient.baseUnit:id,symbol', 'user:id,name', 'reference' => fn (MorphTo $m) => $m->morphWith([OrderLine::class => ['order:id,number']])])
            ->latest('id')->paginate(8)->withQueryString()
            ->through(fn (StockMovement $m) => [
                'id' => $m->id,
                'created_at' => $m->created_at->toIso8601String(),
                'ingredient' => $m->ingredient->name,
                'unit' => $m->ingredient->baseUnit->symbol,
                'type' => $m->type,
                ...$this->reference($m, $request->user()),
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
            'waste' => $request->user()->can('stock.waste') ? WasteController::dialogProps() : null,
            'stats' => collect(['goods_receipt', 'sale', 'waste_void', 'waste_spoiled', 'adjustment'])->mapWithKeys(fn ($t) => [$t => [
                'value' => (int) round($sums[$t]->value ?? 0),
                'refs' => (int) ($sums[$t]->refs ?? 0),
                'count' => (int) ($sums[$t]->n ?? 0),
            ] + ($t === 'adjustment' ? ['latest' => $adjusted ? ['note' => $adjusted->note, 'at' => $adjusted->created_at->toIso8601String()] : null] : [])]),
        ]);
    }
}
