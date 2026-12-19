<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Order;
use App\Models\ParameterValue;
use App\Models\Setting;
use App\Models\Table;
use App\Services\Audit;
use App\Services\BusinessDay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TableController extends Controller
{
    public function index(Request $request): Response
    {
        // The password only goes to people who may change it (settings.outlet); printing fetches it on the print page.
        $edit = $request->user()->can('settings.outlet');

        $today = Order::whereHas('bill', fn ($q) => $q->where('business_date', BusinessDay::date())->where('type', 'dine_in'))->whereNotIn('status', ['rejected', 'voided']);
        $dineIn = (clone $today)->count();

        return Inertia::render('tables/index', [
            'tables' => $this->rows(),
            'area_options' => ParameterValue::options('table_area'),
            'wifi' => ['name' => Setting::get('wifi_name'), 'has_password' => filled(Setting::get('wifi_password')), 'can_edit' => $edit] + ($edit ? ['password' => Setting::get('wifi_password')] : []),
            'qr_orders_today' => $qr = (clone $today)->where('source', 'qr')->count(),
            'qr_share' => $dineIn ? (int) round($qr * 100 / $dineIn) : 0,
        ]);
    }

    public function print(Request $request): Response
    {
        $only = $request->integer('table');
        $inactive = $request->boolean('inactive');

        return Inertia::render('tables/print', [
            'tables' => $this->rows()->filter(fn ($t) => ($t['is_active'] || $inactive) && (! $only || $t['id'] === $only))->values(),
            'large' => $request->query('large', '1') !== '0',
            // On the tent only when asked for (the dialog's tick) and a network name is set; an open network has no password.
            'wifi' => $request->boolean('wifi') && filled(Setting::get('wifi_name')) ? ['name' => Setting::get('wifi_name'), 'password' => Setting::get('wifi_password')] : null,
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
        // Open bill total = live lines of the orders the cashier accepted (the same orders the POS bill lists).
        $open = Bill::where('status', 'open')->with(['orders' => fn ($q) => $q->whereIn('status', ['pending', 'cooking', 'ready', 'served', 'picked_up'])->with('lines')])->get()
            ->mapWithKeys(fn (Bill $b) => [$b->table_id => $b->orders->flatMap->lines->whereNull('voided_at')->sum(fn ($l) => $l->qty * $l->unit_price - $l->discount_amount)]);

        $inUse = Bill::holdingTable()->where('status', 'paid')->pluck('table_id');

        return Table::orderByRaw("nullif(regexp_replace(name, '\D', '', 'g'), '')::int nulls last, name")->get()
            ->map(fn (Table $t) => [...$t->only('id', 'name', 'area', 'seats', 'is_active'), 'has_open_bill' => $open->has($t->id), 'in_use' => ! $open->has($t->id) && $inUse->contains($t->id), 'open_total' => (int) $open->get($t->id, 0), 'qr_url' => $t->guestUrl()]);
    }

    private function assertNoOpenBill(Table $table): void
    {
        if ($table->isOccupied()) {
            throw ValidationException::withMessages(['table' => "Table {$table->name} is in use"]);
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
            'area' => ['required', 'string', 'max:100', ParameterValue::rule('table_area', $table?->area)],
            'seats' => ['required', 'integer', 'min:1', 'max:50'],
            'is_active' => ['boolean'],
        ]);
    }
}
