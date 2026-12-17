<?php

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Models\BillFeedback;
use App\Models\ItemRating;
use App\Models\MenuItem;
use App\Models\Setting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The guest rates what they ate. The token is the only identity; no name, phone, table or total ever leaves here. */
class FeedbackController extends Controller
{
    public function show(string $token): Response
    {
        $fb = BillFeedback::with('bill')->where('token', $token)->first();
        // Unknown, refunded and too old look the same: no detail for someone holding a wrong link.
        $state = match (true) {
            ! $fb || $fb->bill->status === 'cancelled' => 'closed',
            $fb->sent_at !== null => 'sent',
            $fb->ratable() => 'open',
            default => $fb->bill->status === 'paid' ? 'closed' : 'unpaid',
        };
        $logo = Setting::get('logo_path');

        return Inertia::render('guest/feedback', [
            'state' => $state,
            'outlet' => ['name' => Setting::get('outlet_name'), 'logo_url' => $logo ? Storage::disk('public')->url($logo) : null],
            'items' => $state === 'open' ? $fb->items()->map(fn (MenuItem $m) => ['id' => $m->id, 'name' => $m->name, 'photo_url' => $m->photo_path ? Storage::disk('public')->url($m->photo_path) : null])->values() : [],
        ]);
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate([
            'ratings' => ['required', 'array', 'min:1', 'max:60'],
            'ratings.*.menu_item_id' => ['required', 'integer', 'distinct'],
            'ratings.*.stars' => ['required', 'integer', 'between:1,5'],
            'ratings.*.comment' => ['nullable', 'string', 'max:200'],
        ]);

        DB::transaction(function () use ($token, $data) {
            // The row lock makes a double submit (two taps, two devices) rate once.
            $fb = BillFeedback::with('bill')->where('token', $token)->lockForUpdate()->firstOrFail();
            if (! $fb->ratable() || $fb->sent_at) {
                throw ValidationException::withMessages(['ratings' => $fb->sent_at ? 'Feedback was already sent' : 'This bill cannot be rated']);
            }
            $allowed = $fb->items()->pluck('id');
            foreach ($data['ratings'] as $r) {
                $allowed->contains($r['menu_item_id']) || throw ValidationException::withMessages(['ratings' => 'That item was not on this bill']);
                ItemRating::create(['bill_feedback_id' => $fb->id, 'menu_item_id' => $r['menu_item_id'], 'stars' => $r['stars'], 'comment' => filled($r['comment'] ?? null) ? trim($r['comment']) : null]);
            }
            $fb->forceFill(['sent_at' => now()])->save();
        });

        return back();
    }
}
