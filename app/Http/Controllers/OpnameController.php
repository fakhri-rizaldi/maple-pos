<?php

namespace App\Http\Controllers;

use App\Models\Ingredient;
use App\Models\Opname;
use App\Models\OpnameLine;
use App\Models\ParameterValue;
use App\Services\BusinessDay;
use App\Services\OpnameService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Stock Opname: count against the system quantity (stock.opname), review and post (stock.opname_approve). */
class OpnameController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeAny($request);
        $approver = $request->user()->can('stock.opname_approve');

        $opnames = Opname::with('user:id,name')->withCount(['lines', 'lines as counted_count' => fn ($q) => $q->whereNotNull('counted_qty')])->latest('id')->get();
        $posted = DB::table('opname_lines')->whereIn('opname_id', $opnames->where('status', 'posted')->modelKeys())->groupBy('opname_id')
            ->selectRaw('opname_id, count(*) filter (where difference <> 0) as diffs, sum(difference * unit_cost) as net')->get()->keyBy('opname_id');

        $pending = $approver ? $this->pendingTotals($opnames->where('status', 'submitted')->modelKeys()) : collect();
        $rows = $opnames->map(function (Opname $o) use ($posted, $pending, $approver) {
            $diffs = $net = null;
            if ($o->status === 'posted') {
                $diffs = (int) $posted[$o->id]->diffs;
                $net = (int) round($posted[$o->id]->net);
            } elseif ($o->status === 'submitted' && $approver) { // differences of a pending count stay with the approver
                $diffs = (int) $pending[$o->id]->diffs;
                $net = (int) round($pending[$o->id]->net);
            }

            return [
                'id' => $o->id,
                'number' => $o->number,
                'title' => $o->title,
                'scope' => $o->scope.' · '.$o->lines_count.($o->scope === 'All ingredients' ? '' : ' items'),
                'at' => $o->created_at->toIso8601String(),
                'by' => $o->user->name,
                'status' => $o->status,
                'lines' => $o->lines_count,
                'counted' => $o->counted_count,
                'differences' => $diffs,
                'net' => $net,
            ];
        });

        $month = BusinessDay::date()->startOfMonth()->setTimezone('Asia/Jakarta')->startOfDay();
        $lines = OpnameLine::query()->join('opnames', 'opnames.id', '=', 'opname_lines.opname_id')->join('ingredients', 'ingredients.id', '=', 'opname_lines.ingredient_id')
            ->join('units', 'units.id', '=', 'ingredients.base_unit_id')
            ->where('opnames.status', 'posted')->where('opnames.posted_at', '>=', $month);
        $sums = (clone $lines)->selectRaw('count(distinct opnames.id) as counts, coalesce(sum(difference * unit_cost), 0) as net, coalesce(sum(abs(difference) * unit_cost), 0) as moved, coalesce(sum(greatest(expected_qty, 0) * unit_cost), 0) as value')->first();
        $missed = (clone $lines)->groupBy('ingredients.id', 'ingredients.name', 'units.symbol')->havingRaw('sum(difference * unit_cost) < 0')->orderByRaw('sum(difference * unit_cost)')
            ->selectRaw('ingredients.id, ingredients.name, units.symbol as unit, sum(difference) as qty, (array_agg(reason order by abs(difference * unit_cost) desc))[1] as reason')->first();
        $last = $opnames->firstWhere(fn (Opname $o) => $o->status !== 'cancelled');

        return Inertia::render('stock-opname/index', [
            'opnames' => $rows,
            'stats' => [
                'last' => $last ? ['number' => $last->number, 'at' => $last->created_at->toIso8601String(), 'status' => $last->status] : null,
                'net' => (int) round($sums->net),
                'counts' => (int) $sums->counts,
                'accuracy' => $sums->counts ? ($sums->value > 0 ? round(max(0, 1 - $sums->moved / $sums->value) * 100, 2) : 100.0) : null,
                'missed' => $missed ? ['name' => $missed->name, 'qty' => round($missed->qty, 3), 'unit' => $missed->unit, 'reason' => $missed->reason] : null,
            ],
            'can_start' => $request->user()->can('stock.opname'),
            'open_id' => OpnameService::open()?->id,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:100'],
            'scope' => ['nullable', 'in:all,category,items'],
            'category' => ['required_if:scope,category', 'nullable', 'string', 'max:100'],
            'ingredient_ids' => ['required_if:scope,items', 'array', 'max:500'],
            'ingredient_ids.*' => ['integer', Rule::exists('ingredients', 'id')->where('is_active', true)],
        ], ['ingredient_ids.*' => 'Ingredient :position: pick an active ingredient.']);
        if ($open = OpnameService::open()) {
            Inertia::flash('toast', ['type' => 'info', 'message' => 'A count is already open.']);

            return to_route('stock-opname.show', $open);
        }
        $scope = $data['scope'] ?? 'all';
        $query = Ingredient::where('is_active', true);
        [$label, $ids] = match ($scope) {
            'all' => ['All ingredients', $query->pluck('id')],
            'category' => [$data['category'], $query->where('category', $data['category'])->pluck('id')],
            'items' => ['Chosen', collect($data['ingredient_ids'])],
        };
        $title = trim($data['title'] ?? '') ?: ($scope === 'all' ? 'Opname '.now('Asia/Jakarta')->locale('id')->translatedFormat('j M Y') : "$label count");

        $opname = OpnameService::start($request->user(), $title, $label, $ids->all());
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$opname->number} started"]);

        return to_route('stock-opname.show', $opname);
    }

    public function show(Request $request, Opname $opname): Response
    {
        $this->authorizeAny($request);
        $user = $request->user();
        $opname->load('user:id,name');
        $head = [
            'id' => $opname->id,
            'number' => $opname->number,
            'title' => $opname->title,
            'scope' => $opname->scope,
            'status' => $opname->status,
            'by' => $opname->user->name,
            'started_at' => $opname->created_at->toIso8601String(),
            'submitted_at' => $opname->submitted_at?->toIso8601String(),
            'posted_at' => $opname->posted_at?->toIso8601String(),
        ];
        $lines = $opname->lines()->with('ingredient.baseUnit:id,symbol', 'ingredient.purchaseUnits:id,ingredient_id,name,contains_qty')->orderBy('id')->get(); // the order they were listed in, as on the shelf

        if ($opname->status !== 'counting' && $user->can('stock.opname_approve')) {
            return $this->review($opname, $head, $lines);
        }

        $expected = OpnameService::expected($opname);

        return Inertia::render('stock-opname/count', [
            'opname' => $head,
            'lines' => $lines->map(fn (OpnameLine $l) => [
                'id' => $l->id,
                'ingredient' => $l->ingredient->name,
                'unit' => $l->ingredient->baseUnit->symbol,
                'hint' => ($pu = $l->ingredient->purchaseUnits->sortBy('id')->firstWhere('contains_qty', '!=', 1)) ? "{$pu->name} = ".number_format($pu->contains_qty, 0, ',', '.')." {$l->ingredient->baseUnit->symbol}" : null,
                'system' => $expected[$l->id] ?? 0.0,
                'counted' => $l->counted_qty,
                'note' => $l->note,
                'reason' => $l->reason,
            ])->all(),
            'reasons' => ParameterValue::options('opname_reason'),
            'editable' => $opname->status === 'counting' && $user->can('stock.opname'),
        ]);
    }

    public function update(Request $request, Opname $opname): RedirectResponse
    {
        OpnameService::saveCount($opname, $this->countInput($request, $opname), submit: false);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Draft saved']);

        return back();
    }

    public function submit(Request $request, Opname $opname): RedirectResponse
    {
        OpnameService::saveCount($opname, $this->countInput($request, $opname), submit: true);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$opname->number} submitted for approval"]);

        return to_route('stock-opname.index');
    }

    public function approve(Request $request, Opname $opname): RedirectResponse
    {
        $data = $request->validate(['reasons' => ['nullable', 'array'], 'reasons.*' => ['nullable', 'string', 'max:100']]);
        $posted = OpnameService::approve($opname, $request->user(), array_map('strval', $data['reasons'] ?? []));
        Inertia::flash('toast', $posted
            ? ['type' => 'success', 'message' => "{$opname->number} posted · stock updated"]
            : ['type' => 'info', 'message' => "{$opname->number} was already posted"]);

        return to_route('stock-opname.show', $opname);
    }

    public function reject(Opname $opname): RedirectResponse
    {
        OpnameService::reject($opname);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$opname->number} sent back for recount"]);

        return to_route('stock-opname.index');
    }

    public function cancel(Request $request, Opname $opname): RedirectResponse
    {
        // A counter may drop only their own running count; once submitted only the approver can.
        $user = $request->user();
        abort_unless($user->can('stock.opname_approve') || ($opname->status === 'counting' && $opname->user_id === $user->id && $user->can('stock.opname')), 403);
        OpnameService::cancel($opname);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$opname->number} cancelled"]);

        return to_route('stock-opname.index');
    }

    private function review(Opname $opname, array $head, $lines): Response
    {
        $posted = $opname->status === 'posted';
        $expected = $posted ? [] : OpnameService::expected($opname);
        $rows = $lines->map(function (OpnameLine $l) use ($posted, $expected) {
            $exp = $posted ? $l->expected_qty : ($expected[$l->id] ?? 0.0);
            $cost = $posted ? $l->unit_cost : $l->ingredient->avg_cost;
            $diff = $l->counted_qty === null ? 0.0 : round($l->counted_qty - $exp, 3);

            return [
                'id' => $l->id,
                'ingredient' => $l->ingredient->name,
                'unit' => $l->ingredient->baseUnit->symbol,
                'system' => $exp,
                'counted' => $l->counted_qty,
                'difference' => $diff,
                'value' => (int) round($diff * $cost),
                'stock_value' => max($exp, 0) * $cost,
                'left_empty' => $l->left_empty,
                'reason' => $l->reason,
                'note' => $l->note,
            ];
        });
        $diffs = $rows->where('difference', '!=', 0);
        $stockValue = (int) round($rows->sum('stock_value'));
        $moved = $diffs->sum(fn ($r) => abs($r['value']));

        return Inertia::render('stock-opname/review', [
            'opname' => $head,
            'lines' => $rows->map(fn ($r) => collect($r)->except('stock_value'))->all(),
            'stats' => [
                'items' => $rows->count(),
                'left_empty' => $rows->where('left_empty', true)->count(),
                'differences' => $diffs->count(),
                'net' => (int) $diffs->sum('value'),
                'stock_value' => $stockValue,
                'accuracy' => $stockValue > 0 ? round(max(0, 1 - $moved / $stockValue) * 100, 2) : 100.0,
            ],
            'reasons' => ParameterValue::options('opname_reason'),
        ]);
    }

    /** Difference count and net value of submitted counts at the current average cost, one query for all of them. */
    private function pendingTotals(array $opnameIds)
    {
        return DB::table('opname_lines as l')->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')->whereIn('l.opname_id', $opnameIds)->groupBy('l.opname_id')
            ->selectRaw('l.opname_id, count(*) filter (where round(l.counted_qty - x.expected, 3) <> 0) as diffs, coalesce(sum((l.counted_qty - x.expected) * i.avg_cost), 0) as net')
            ->crossJoin(DB::raw('lateral (select l.snapshot_qty + coalesce((select sum(m.qty_change) from stock_movements m where m.ingredient_id = l.ingredient_id and m.id > l.snapshot_movement_id and (l.submit_movement_id is null or m.id <= l.submit_movement_id)), 0) as expected) x'))
            ->get()->keyBy('opname_id');
    }

    /** @return array<int, array{counted_qty: mixed, note: ?string, reason?: ?string}> */
    private function countInput(Request $request, Opname $opname): array
    {
        // Per line: a reason switched off in Parameters after it was picked stays valid for that line.
        $saved = $opname->lines()->pluck('reason', 'id');
        $rules = collect((array) $request->input('reasons'))->keys()
            ->filter(fn ($id) => $saved->has($id)) // one query per rule: never for ids that are not lines of this count
            ->mapWithKeys(fn ($id) => ["reasons.$id" => ['nullable', 'string', ParameterValue::rule('opname_reason', $saved[$id] ?? null)]])->all();
        $data = $request->validate([
            'lines' => ['present', 'array', 'max:1000'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.counted_qty' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
            'reasons' => ['nullable', 'array'],
        ] + $rules, [
            'lines.*.id' => 'Line :position: reload the page and try again.',
            'lines.*.counted_qty' => 'Line :position: enter the counted quantity, 0 or more.',
            'lines.*.note' => 'Line :position: the note is too long.',
        ]);

        $reasons = $data['reasons'] ?? [];

        // A line without a `reasons` entry keeps the reason it has.
        return collect($data['lines'])->mapWithKeys(fn ($l) => [(int) $l['id'] => ['counted_qty' => $l['counted_qty'] ?? null, 'note' => $l['note'] ?? null]
            + (array_key_exists($l['id'], $reasons) ? ['reason' => $reasons[$l['id']]] : [])])->all();
    }

    private function authorizeAny(Request $request): void
    {
        abort_unless($request->user()->can('stock.opname') || $request->user()->can('stock.opname_approve'), 403);
    }
}
