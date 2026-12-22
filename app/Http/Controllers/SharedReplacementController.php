<?php

namespace App\Http\Controllers;

use App\Models\Ingredient;
use App\Models\SharedReplacement;
use App\Services\SharedCosts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Replace action (kitchen, stock.replace_shared) and the cycle history (Owner, costs.manage). Undo rights are checked in SharedCosts. */
class SharedReplacementController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('costs/shared', [
            'ingredients' => Ingredient::whereNotNull('shared_batch_qty')->with('baseUnit')->orderBy('name')->get()->map(fn (Ingredient $i) => [
                'id' => $i->id, 'name' => $i->name,
                'per_portion' => SharedCosts::perPortion($i), 'unit' => $i->baseUnit->symbol, 'batch_qty' => $i->shared_batch_qty,
                'current' => ($c = SharedCosts::current($i)) ? [...$c, 'from' => $c['from']->toIso8601String()] : null,
                // The newest 30 cycles (31 replacements): the page stays fast however often Replace was tapped.
                'cycles' => SharedCosts::cycles($i, 31)->map(fn ($c) => [...$c, 'from' => $c['from']->toIso8601String(), 'to' => $c['to']->toIso8601String()])->all(),
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $i = Ingredient::whereNotNull('shared_batch_qty')->findOrFail($request->validate(['ingredient_id' => ['required', 'integer']])['ingredient_id']);
        $r = SharedCosts::replace($i, $request->user());
        // Like sales, a replace may take stock below zero; the kitchen is told to book the purchase.
        $i->refresh()->stock_qty < 0 && Inertia::flash('toast', ['type' => 'warning', 'message' => "Stock for {$i->name} is now below zero. Record the purchase in Goods receipts."]);
        Inertia::flash('replacement', ['id' => $r->id, 'name' => $i->name, 'minutes' => SharedCosts::UNDO_MINUTES]);

        return back();
    }

    public function undo(Request $request, SharedReplacement $replacement): RedirectResponse
    {
        SharedCosts::undo($replacement, $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Replacement undone']);

        return back();
    }
}
