<?php

namespace App\Http\Controllers;

use App\Models\Shift;
use App\Services\ShiftService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Cash shift open/close; the rules live in ShiftService. Routes are gated by pos.shift. */
class ShiftController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'opening_cash' => ['required', 'integer', 'min:0', 'max:'.ShiftService::MAX_CASH],
        ]);
        ShiftService::open($request->user(), $data['opening_cash'], $data['idempotency_key']);

        return $this->done('Shift started');
    }

    public function close(Request $request, Shift $shift): RedirectResponse
    {
        $data = $request->validate([
            'counted_cash' => ['required', 'integer', 'min:0', 'max:'.ShiftService::MAX_CASH],
            'close_note' => ['nullable', 'string', 'max:200'],
        ]);
        ShiftService::close($shift, $request->user(), $data['counted_cash'], $data['close_note'] ?? null);

        return $this->done('Shift closed');
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
