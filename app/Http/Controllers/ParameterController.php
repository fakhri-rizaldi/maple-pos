<?php

namespace App\Http\Controllers;

use App\Models\MenuCategory;
use App\Models\ParameterValue;
use App\Models\Unit;
use App\Services\Audit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Master Data > Parameters: units and menu categories use their own tables, every other list lives in parameter_values. */
class ParameterController extends Controller
{
    private const TITLES = ['units' => ['Units of measure', 'Stock'], 'menu_categories' => ['Menu categories', 'Sales']];

    public function index(Request $request): Response
    {
        $group = $request->query('group', 'units');
        abort_unless($this->known($group), 404);
        $param = ParameterValue::groupBy('group')->selectRaw('"group", count(*) as n')->pluck('n', 'group');

        $sections = [];
        foreach ([...self::TITLES, ...ParameterValue::GROUPS] as $key => [$title, $section]) {
            $sections[$section][] = ['key' => $key, 'title' => $title, 'count' => match ($key) {
                'units' => Unit::count(), 'menu_categories' => MenuCategory::count(), default => (int) ($param[$key] ?? 0),
            }];
        }
        // Stock, Sales, Purchasing in that order.
        $sections = collect(['Stock', 'Sales', 'Purchasing'])->map(fn ($s) => ['title' => $s, 'groups' => $sections[$s]])->all();

        return Inertia::render('parameters/index', [
            'sections' => $sections,
            'group' => $group,
            'title' => self::TITLES[$group][0] ?? ParameterValue::GROUPS[$group][0],
            'rows' => match ($group) {
                'units' => $this->unitRows(),
                'menu_categories' => $this->menuCategoryRows(),
                default => $this->valueRows($group),
            },
        ]);
    }

    public function store(Request $request, string $group): RedirectResponse
    {
        abort_unless($this->known($group), 404);
        $model = match ($group) {
            'units' => Unit::create($this->unitData($request) + ['is_base' => false]),
            'menu_categories' => MenuCategory::create($this->categoryData($request) + ['sort' => (int) MenuCategory::max('sort') + 1]),
            default => ParameterValue::create($this->valueData($request, $group) + ['group' => $group, 'sort' => (int) ParameterValue::where('group', $group)->max('sort') + 1]),
        };
        Audit::log('parameter.created', $model, ['group' => $group]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Added']);

        return back();
    }

    public function update(Request $request, string $group, int $id): RedirectResponse
    {
        abort_unless($this->known($group), 404);
        $model = $this->find($group, $id);
        $used = $this->used($group, $model);

        if ($group === 'units') {
            if ($model->is_base) {
                throw new ConflictHttpException('Base units are locked.');
            }
            $data = $this->unitData($request, $model);
            if ($used > 0 && $data['type'] !== $model->type) {
                throw ValidationException::withMessages(['type' => 'The type cannot change once the unit is used.']);
            }
        } elseif ($group === 'menu_categories') {
            $data = $this->categoryData($request, $model);
        } else {
            $data = $this->valueData($request, $group, $model);
            if ($used > 0 && $data['name'] !== $model->name) {
                // Records keep the text they were saved with, so a used value is renamed by adding a new one.
                throw ValidationException::withMessages(['name' => 'In use: it cannot be renamed. Deactivate it and add a new value.']);
            }
        }
        $model->update($data);
        Audit::log('parameter.updated', $model, ['group' => $group]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved']);

        return back();
    }

    public function destroy(string $group, int $id): RedirectResponse
    {
        abort_unless($this->known($group), 404);
        $model = $this->find($group, $id);
        if ($group === 'units' && $model->is_base) {
            throw new ConflictHttpException('Base units are locked.');
        }
        if ($this->used($group, $model) > 0) {
            throw new ConflictHttpException('This value is in use, so it cannot be deleted. Deactivate it instead.');
        }
        $model->delete();
        Audit::log('parameter.deleted', null, ['group' => $group, 'name' => $model->name]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Deleted']);

        return back();
    }

    private function known(string $group): bool
    {
        return isset(self::TITLES[$group]) || isset(ParameterValue::GROUPS[$group]);
    }

    private function find(string $group, int $id): Model
    {
        return match ($group) {
            'units' => Unit::findOrFail($id),
            'menu_categories' => MenuCategory::findOrFail($id),
            default => ParameterValue::where('group', $group)->findOrFail($id),
        };
    }

    private function used(string $group, Model $m): int
    {
        return match ($group) {
            'units' => ($m->is_base ? DB::table('ingredients')->where('base_unit_id', $m->id)->count() : 0) + DB::table('recipe_lines')->where('unit_id', $m->id)->count(),
            'menu_categories' => $m->items()->count(),
            default => ParameterValue::usage($group)[$m->name] ?? 0,
        };
    }

    private function unitRows(): array
    {
        $ingredients = DB::table('ingredients')->groupBy('base_unit_id')->selectRaw('base_unit_id, count(*) as n')->pluck('n', 'base_unit_id');
        $lines = DB::table('recipe_lines')->groupBy('unit_id')->selectRaw('unit_id, count(*) as n')->pluck('n', 'unit_id');

        return Unit::orderBy('id')->get()->map(fn (Unit $u) => [
            ...$u->only('id', 'name', 'symbol', 'type', 'factor', 'is_base', 'is_active'),
            'used' => (int) ($u->is_base ? $ingredients[$u->id] ?? 0 : 0) + (int) ($lines[$u->id] ?? 0),
            'used_label' => $u->is_base ? $this->count((int) ($ingredients[$u->id] ?? 0), 'ingredient') : $this->count((int) ($lines[$u->id] ?? 0), 'recipe line'),
        ])->all();
    }

    private function menuCategoryRows(): array
    {
        return MenuCategory::withCount('items')->orderBy('sort')->orderBy('id')->get()->map(fn (MenuCategory $c) => [
            ...$c->only('id', 'name', 'sort', 'is_active'), 'used' => $c->items_count, 'used_label' => $this->count($c->items_count, 'item'),
        ])->all();
    }

    private function count(int $n, string $noun): string
    {
        return $n.' '.$noun.($n === 1 ? '' : 's');
    }

    private function valueRows(string $group): array
    {
        $usage = ParameterValue::usage($group);

        return ParameterValue::where('group', $group)->orderBy('sort')->orderBy('name')->get()->map(fn (ParameterValue $v) => [
            ...$v->only('id', 'name', 'is_active'), 'used' => $usage[$v->name] ?? 0,
        ])->all();
    }

    private function active(Request $request): void
    {
        // Form posts send "true"/"false" strings.
        if (in_array($request->input('is_active'), ['true', 'false'], true)) {
            $request->merge(['is_active' => $request->boolean('is_active')]);
        }
    }

    private function unitData(Request $request, ?Unit $unit = null): array
    {
        $this->active($request);

        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'symbol' => ['required', 'string', 'max:10', Rule::unique('units', 'symbol')->ignore($unit)],
            'type' => ['required', Rule::in(['weight', 'volume', 'count'])],
            'factor' => ['required', 'numeric', 'gt:0', 'max:99999999'], // how many base units one of this unit is
            'is_active' => ['required', 'boolean'],
        ]);
    }

    private function categoryData(Request $request, ?MenuCategory $category = null): array
    {
        $this->active($request);

        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('menu_categories', 'name')->ignore($category)],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['required', 'boolean'],
        ]);
    }

    private function valueData(Request $request, string $group, ?ParameterValue $value = null): array
    {
        $this->active($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('parameter_values', 'name')->where('group', $group)->ignore($value)],
            'is_active' => ['required', 'boolean'],
        ]);

        return $group === 'payment_term' ? $data + ['meta' => ['days' => ParameterValue::termDays($data['name'])]] : $data;
    }
}
