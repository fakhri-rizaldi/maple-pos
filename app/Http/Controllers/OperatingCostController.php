<?php

namespace App\Http\Controllers;

use App\Models\OperatingCost;
use App\Models\OperatingCostCategory;
use App\Services\Audit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Monthly costs outside recipes (rent, wages...). Permission costs.manage is enforced by the route group. */
class OperatingCostController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('costs/index', [
            'costs' => OperatingCost::with(['category', 'months'])->orderBy('name')->get()->map(fn (OperatingCost $c) => [
                'id' => $c->id, 'name' => $c->name, 'category' => (string) $c->category_id,
                'monthly_amount' => $c->category->kind === 'variable' ? $c->monthAmount($this->editMonth($c->active_from, $c->active_until)) : $c->monthly_amount,
                'active_from' => $c->active_from->toDateString(), 'active_until' => $c->active_until?->toDateString(),
            ]),
            'categories' => $this->categories()->orderBy('sort')->orderBy('id')->pluck('name', 'id'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $cost = DB::transaction(fn () => $this->saveMonth(OperatingCost::create($this->validated($request))));
        Audit::log('cost.created', $cost);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Operating cost added']);

        return back();
    }

    public function update(Request $request, OperatingCost $cost): RedirectResponse
    {
        DB::transaction(function () use ($request, $cost) {
            $cost->update($this->validated($request));
            $this->saveMonth($cost);
        });
        Audit::log('cost.updated', $cost);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Operating cost saved']);

        return back();
    }

    public function destroy(OperatingCost $cost): RedirectResponse
    {
        $cost->delete();
        Audit::log('cost.deleted', $cost);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Operating cost deleted']);

        return back();
    }

    /** A variable cost's amount is kept per month: the first entry at its start, later edits on the current month. */
    private function saveMonth(OperatingCost $cost): OperatingCost
    {
        if ($cost->category()->value('kind') === 'variable') {
            $month = $cost->months()->exists() ? $this->editMonth($cost->active_from, $cost->active_until) : CarbonImmutable::parse($cost->active_from)->startOfMonth();
            $cost->months()->updateOrCreate(['month' => $month->toDateString()], ['amount' => $cost->monthly_amount]);
        }

        return $cost;
    }

    /** The current month, kept inside the months the cost runs. */
    private function editMonth(CarbonInterface $from, ?CarbonInterface $until): CarbonImmutable
    {
        $month = max(CarbonImmutable::parse(today()->toDateString()), CarbonImmutable::parse($from->toDateString()));

        return ($until ? min($month, CarbonImmutable::parse($until->toDateString())) : $month)->startOfMonth();
    }

    /** Depreciation needs an asset value and a life, which this form does not ask for. */
    private function categories(): Builder
    {
        return OperatingCostCategory::where('kind', '!=', 'depreciation');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'integer', Rule::in($this->categories()->pluck('id')->all())],
            'monthly_amount' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'active_from' => ['required', 'date'],
            'active_until' => ['nullable', 'date', 'after_or_equal:active_from'],
        ]);
        $data['category_id'] = $data['category'];
        unset($data['category']);

        return $data;
    }
}
