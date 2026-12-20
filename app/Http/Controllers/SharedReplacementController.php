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
            'ingredients' => Ingredient::whereNotNull('shared_batch_qty')->orderBy('name')->get()->map(fn (Ingredient $i) => [
                'id' => $i->id, 'name' => $i->name,
                'per_portion' => SharedCosts::perPortion($i),
                'cycles' => SharedCosts::cycles($i)->map(fn ($c) => [...$c, 'from' => $c['from']->toIso8601String(), 'to' => $c['to']->toIso8601String()])->all(),
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $i = Ingredient::whereNotNull('shared_batch_qty')->findOrFail($request->validate(['ingredient_id' => ['required', 'integer']])['ingredient_id']);
        $r = SharedCosts::replace($i, $request->user());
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
