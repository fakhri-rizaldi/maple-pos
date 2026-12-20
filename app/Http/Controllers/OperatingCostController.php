<?php

namespace App\Http\Controllers;

use App\Models\OperatingCost;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Monthly costs outside recipes (rent, wages...). Permission costs.manage is enforced by the route group. */
class OperatingCostController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('costs/index', [
            'costs' => OperatingCost::orderBy('name')->get()->map(fn (OperatingCost $c) => [
                'id' => $c->id, 'name' => $c->name, 'category' => $c->category, 'monthly_amount' => $c->monthly_amount,
                'active_from' => $c->active_from->toDateString(), 'active_until' => $c->active_until?->toDateString(),
            ]),
            'categories' => OperatingCost::CATEGORIES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $cost = OperatingCost::create($this->validated($request));
        Audit::log('cost.created', $cost);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Operating cost added']);

        return back();
    }

    public function update(Request $request, OperatingCost $cost): RedirectResponse
    {
        $cost->update($this->validated($request));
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

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::in(array_keys(OperatingCost::CATEGORIES))],
            'monthly_amount' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'active_from' => ['required', 'date'],
            'active_until' => ['nullable', 'date', 'after_or_equal:active_from'],
        ]);
    }
}
