<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Table;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TableController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('tables/index', ['tables' => $this->rows()]);
    }

    public function print(Request $request): Response
    {
        $only = $request->integer('table');

        return Inertia::render('tables/print', [
            'tables' => $this->rows()->filter(fn ($t) => $t['is_active'] && (! $only || $t['id'] === $only))->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $table = Table::create($this->validated($request) + ['is_active' => true]);
        Audit::log('table.saved', $table);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Table added']);

        return back();
    }

    public function update(Request $request, Table $table): RedirectResponse
    {
        $data = $this->validated($request, $table);
        DB::transaction(function () use ($data, $table) {
            // Same row lock OrderService::place takes, so no bill can open while the table is deactivated.
            $table = Table::lockForUpdate()->findOrFail($table->id);
            // An omitted is_active keeps the current value (never silently reactivates).
            if (! ($data['is_active'] ?? $table->is_active)) {
                $this->assertNoOpenBill($table);
            }
            $table->update($data);
            Audit::log('table.saved', $table);
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Table saved']);

        return back();
    }

    public function destroy(Table $table): RedirectResponse
    {
        $this->assertNoOpenBill($table);
        // Bill history must keep its table, so a referenced table can only be deactivated.
        if (Bill::where('table_id', $table->id)->exists()) {
            throw ValidationException::withMessages(['table' => "Table {$table->name} has bills. Deactivate it instead."]);
        }
        $table->delete();
        Audit::log('table.deleted', null, ['name' => $table->name]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Table deleted']);

        return back();
    }

    public function regenerate(Table $table): RedirectResponse
    {
        $table->regenerateToken();
        Inertia::flash('toast', ['type' => 'success', 'message' => "New QR for {$table->name}. The old printed QR no longer works"]);

        return back();
    }

    private function rows()
    {
        $open = Bill::where('status', 'open')->pluck('table_id')->all();

        return Table::orderByRaw("nullif(regexp_replace(name, '\D', '', 'g'), '')::int nulls last, name")->get()
            ->map(fn (Table $t) => [...$t->only('id', 'name', 'area', 'seats', 'is_active'), 'has_open_bill' => in_array($t->id, $open), 'qr_url' => $t->guestUrl()]);
    }

    private function assertNoOpenBill(Table $table): void
    {
        if ($table->hasOpenBill()) {
            throw ValidationException::withMessages(['table' => "Table {$table->name} has an open bill"]);
        }
    }

    private function validated(Request $request, ?Table $table = null): array
    {
        // Form posts send "true"/"false" strings; read them as booleans instead of rejecting or trusting them.
        if (in_array($request->input('is_active'), ['true', 'false'], true)) {
            $request->merge(['is_active' => $request->boolean('is_active')]);
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:50', Rule::unique('tables', 'name')->ignore($table)],
            'area' => ['required', 'string', 'max:100'],
            'seats' => ['required', 'integer', 'min:1', 'max:50'],
            'is_active' => ['boolean'],
        ]);
    }
}
