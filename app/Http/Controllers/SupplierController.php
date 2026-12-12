<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SupplierController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('suppliers/index', [
            'suppliers' => Supplier::withCount('ingredients')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $supplier = Supplier::create($this->validated($request));
        Audit::log('supplier.created', $supplier);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Supplier added']);

        return back();
    }

    public function update(Request $request, Supplier $supplier): RedirectResponse
    {
        $supplier->update($this->validated($request));
        Audit::log('supplier.updated', $supplier);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Supplier saved']);

        return back();
    }

    public function destroy(Supplier $supplier): RedirectResponse
    {
        $supplier->update(['is_active' => false]);
        Audit::log('supplier.deactivated', $supplier);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Supplier deactivated']);

        return back();
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'lead_time_days' => ['required', 'integer', 'min:0', 'max:60'],
            'delivery_days' => ['present', 'array'],
            'delivery_days.*' => ['distinct', Rule::in(Supplier::DAYS)],
            'note' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['required', 'boolean'],
        ]);
    }
}
