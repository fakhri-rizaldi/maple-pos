<?php

namespace App\Http\Controllers;

use App\Models\OperatingCost;
use App\Models\OperatingCostCategory;
use App\Models\User;
use App\Services\Audit;
use App\Services\CostBreakdown;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Monthly costs outside recipes (rent, salaries...), shown one month at a time. Permission costs.manage is enforced by the route group. */
class OperatingCostController extends Controller
{
    public function index(Request $request): Response
    {
        $today = today();
        $asked = (string) $request->query('month');
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $asked) ? $asked : $today->format('Y-m');
        $from = CarbonImmutable::parse("$month-01");
        $to = $from->endOfMonth()->startOfDay();
        $all = OperatingCost::with(['category', 'months', 'user.roles'])->orderBy('name')->orderBy('active_from')->orderBy('id')->get();
        $costs = $all->filter(fn (OperatingCost $c) => $c->runsIn($from))->values();

        return Inertia::render('costs/index', [
            'month' => $month,
            'today' => $today->toDateString(),
            'total' => CostBreakdown::operating($from, $to, $costs),
            'categories' => OperatingCostCategory::orderBy('sort')->orderBy('id')->get()->map(fn (OperatingCostCategory $k) => [
                'id' => $k->id, 'name' => $k->name, 'kind' => $k->kind,
                'total' => CostBreakdown::operating($from, $to, $costs->where('category_id', $k->id)),
            ]),
            'costs' => $costs->map(fn (OperatingCost $c) => [
                'id' => $c->id, 'name' => $c->name, 'category' => $c->category_id,
                'user_id' => $c->user_id, 'role_label' => $c->user?->roles->first()?->name ?? $c->role_label,
                'monthly_amount' => $c->monthly_amount, 'month_amount' => $c->monthAmount($from),
                // Variable costs: the amount entered for this month, and the latest one before it.
                'entry' => $c->months->first(fn ($m) => $m->month->format('Y-m') === $month)?->amount,
                'previous' => $c->months->filter(fn ($m) => $m->month->format('Y-m') < $month)->sortByDesc('month')->first()?->amount,
                'asset_value' => $c->asset_value, 'life_months' => $c->life_months,
                'active_from' => $c->active_from->toDateString(), 'active_until' => $c->active_until?->toDateString(),
            ]),
            'staff' => User::where('is_active', true)->with('roles')->orderBy('name')->get()
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->roles->first()?->name]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$kind, $data] = $this->validated($request);
        $cost = DB::transaction(function () use ($kind, $data) {
            $cost = OperatingCost::create($data);
            if ($kind === 'variable') {
                // The first entry sits at the month the cost starts, so every month from there has an amount.
                $cost->months()->create(['month' => $cost->active_from->startOfMonth()->toDateString(), 'amount' => $cost->monthly_amount]);
            }

            return $cost;
        });
        Audit::log('cost.created', $cost);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Operating cost added']);

        return back();
    }

    public function update(Request $request, OperatingCost $cost): RedirectResponse
    {
        [$kind, $data] = $this->validated($request, $cost);
        $saved = DB::transaction(function () use ($request, $kind, $data, $cost) {
            $today = today()->toDateString();
            $ended = $cost->active_until && $cost->active_until->toDateString() < $today;

            if ($kind === 'variable') {
                $amount = $data['monthly_amount'] ?? null;
                unset($data['monthly_amount']);
                $cost->update($data);
                if ($amount !== null) {
                    $this->saveMonth($cost, $request->input('month'), (int) $amount, $ended);
                }

                return $cost;
            }

            if ($kind === 'depreciation' || $data['monthly_amount'] === $cost->monthly_amount) {
                $cost->update($data);

                return $cost;
            }

            // A new fixed or salary amount never re-prices days already past.
            if ($ended) {
                throw ValidationException::withMessages(['monthly_amount' => 'This cost has ended. Add a new one for a new amount.']);
            }
            if ($cost->active_from->toDateString() >= $today) {
                $cost->update($data);

                return $cost;
            }
            $from = substr($data['active_from'], 0, 10);
            $change = max($today, $from);
            if ($data['active_until'] !== null && substr($data['active_until'], 0, 10) < $change) {
                throw ValidationException::withMessages(['active_until' => 'A new amount applies from '.$change.', after this date.']);
            }
            $next = OperatingCost::create(['active_from' => $change] + $data);
            $last = CarbonImmutable::parse($change)->subDay()->toDateString();
            $cost->update([
                // A past "Active from" corrects the old row's start; a later one only dates the new amount.
                'active_from' => $from < $today ? $from : $cost->active_from->toDateString(),
                'active_until' => min($cost->active_until?->toDateString() ?? $last, $last),
            ]);

            return $next;
        });
        Audit::log('cost.updated', $saved);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Operating cost saved']);

        return back();
    }

    /** Delete removes a cost for good, past months included; with ?end=1 a cost that has run keeps its past days and ends yesterday at the latest. */
    public function destroy(Request $request, OperatingCost $cost): RedirectResponse
    {
        $end = $request->boolean('end') && $cost->active_from->toDateString() < today()->toDateString();
        if ($end) {
            $yesterday = today()->subDay()->toDateString();
            $cost->update(['active_until' => min($cost->active_until?->toDateString() ?? $yesterday, $yesterday)]);
        } else {
            $cost->delete();
        }
        Audit::log($end ? 'cost.ended' : 'cost.deleted', $cost);
        Inertia::flash('toast', ['type' => 'success', 'message' => $end ? 'Operating cost ended' : 'Operating cost deleted']);

        return back();
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $category = OperatingCostCategory::create($this->validatedCategory($request) + ['sort' => (int) OperatingCostCategory::max('sort') + 1]);
        Audit::log('cost_category.created', $category);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Category added']);

        return back();
    }

    public function updateCategory(Request $request, OperatingCostCategory $category): RedirectResponse
    {
        $data = $this->validatedCategory($request);
        // Another kind would re-price the months already counted.
        if ($data['kind'] !== $category->kind && $category->costs()->exists()) {
            throw ValidationException::withMessages(['kind' => 'Move or delete its costs first']);
        }
        $category->update($data);
        Audit::log('cost_category.updated', $category);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Category saved']);

        return back();
    }

    public function destroyCategory(OperatingCostCategory $category): RedirectResponse
    {
        if ($category->costs()->exists()) {
            throw ValidationException::withMessages(['category' => 'Move or delete its costs first']);
        }
        $category->delete();
        Audit::log('cost_category.deleted', $category);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Category deleted']);

        return back();
    }

    /** A variable amount writes one month's entry: the month asked for, else the current one, and only if the cost runs in it. */
    private function saveMonth(OperatingCost $cost, ?string $month, int $amount, bool $ended): void
    {
        $at = CarbonImmutable::parse($month ? "$month-01" : today()->toDateString())->startOfMonth();
        $entry = $cost->months()->where('month', $at->toDateString())->first();
        if (! $cost->runsIn($at)) {
            // The form sends back the amount the month already has, e.g. while ending the cost: nothing to say then.
            if ($entry?->amount !== $amount) {
                throw ValidationException::withMessages(['monthly_amount' => 'This cost does not run in '.$at->format('F Y').'.']);
            }

            return;
        }
        // An ended cost keeps what a past month was given; a month still without an entry may get its late bill.
        if ($ended && $entry && $at->format('Y-m') < today()->format('Y-m')) {
            if ($entry->amount !== $amount) {
                throw ValidationException::withMessages(['monthly_amount' => 'This cost has ended; '.$at->format('F Y').' keeps its amount.']);
            }

            return;
        }
        $cost->months()->updateOrCreate(['month' => $at->toDateString()], ['amount' => $amount]);
        $cost->update(['monthly_amount' => $amount]);
    }

    private function validatedCategory(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'kind' => ['required', Rule::in(['fixed', 'variable', 'salary', 'depreciation'])],
        ]);
    }

    /** @return array{string, array<string, mixed>} the category's kind and the columns to save */
    private function validated(Request $request, ?OperatingCost $cost = null): array
    {
        $kind = OperatingCostCategory::find((int) $request->input('category'))?->kind ?? 'fixed';
        $salary = $kind === 'salary';
        $depreciation = $kind === 'depreciation';
        $money = ['integer', 'min:0', 'max:1000000000'];
        $data = $request->validate([
            'category' => ['required', 'integer', Rule::exists('operating_cost_categories', 'id')],
            'name' => [$salary ? 'required_without:user_id' : 'required', 'nullable', 'string', 'max:255'],
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'role_label' => ['nullable', 'string', 'max:40'],
            'monthly_amount' => $depreciation ? ['nullable'] : [$kind === 'variable' && $cost ? 'nullable' : 'required', ...$money],
            'asset_value' => $depreciation ? ['required', ...$money] : ['nullable'],
            'life_months' => $depreciation ? ['required', 'integer', 'min:1', 'max:600'] : ['nullable'],
            'month' => ['nullable', 'date_format:Y-m'],
            'active_from' => ['required', 'date'],
            'active_until' => ['nullable', 'date', 'after_or_equal:active_from'],
        ]);
        if ($cost && $cost->category->kind !== $kind) {
            throw ValidationException::withMessages(['category' => 'Pick a category of the same kind.']);
        }

        $user = $salary && isset($data['user_id']) ? User::find($data['user_id']) : null;
        $columns = [
            'category_id' => (int) $data['category'],
            'name' => $user?->name ?? $data['name'],
            'user_id' => $user?->id,
            'role_label' => $salary && ! $user ? ($data['role_label'] ?? null) : null,
            'asset_value' => $depreciation ? (int) $data['asset_value'] : null,
            'life_months' => $depreciation ? (int) $data['life_months'] : null,
            'active_from' => $data['active_from'],
        ];
        // The depreciation form has no end date: keep what is there.
        if (! $depreciation || array_key_exists('active_until', $data)) {
            $columns['active_until'] = $data['active_until'] ?? null;
        }
        $amount = $depreciation ? intdiv($columns['asset_value'], $columns['life_months']) : ($data['monthly_amount'] ?? null);
        if ($amount !== null) {
            $columns['monthly_amount'] = (int) $amount;
        }

        return [$kind, $columns];
    }
}
