<?php

namespace App\Http\Controllers;

use App\Services\Notify;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Everything here is scoped to the signed-in user's own rows: there is no id of another user to pass. */
class NotificationController extends Controller
{
    /** Own rows of the last 30 days (reading never depends on the prune job). */
    private function mine(Request $request)
    {
        return DB::table('notifications')->where('notifiable_type', $request->user()->getMorphClass())->where('notifiable_id', $request->user()->id)
            ->where('created_at', '>=', Carbon::now()->subDays(Notify::KEEP_DAYS));
    }

    /** Bell counts: one aggregate query, also used for the shared page prop. */
    public static function counts(Request $request): array
    {
        $c = DB::table('notifications')->where('notifiable_type', $request->user()->getMorphClass())->where('notifiable_id', $request->user()->id)
            ->where('in_bell', true)->where('created_at', '>=', Carbon::now()->subDays(Notify::KEEP_DAYS))
            ->selectRaw('count(*) filter (where read_at is null) as unread, count(*) filter (where needs_action) as needs_action')->first();

        return ['unread' => (int) $c->unread, 'needs_action' => (int) $c->needs_action];
    }

    /**
     * No `after`: the bell list (newest 50, bell items only).
     * With `after` (ISO time): everything created since, bell or not, for popups and sounds when the websocket is down.
     */
    public function index(Request $request): JsonResponse
    {
        $after = $request->validate(['after' => ['nullable', 'date']])['after'] ?? null;
        $rows = $after
            ? $this->mine($request)->where('created_at', '>=', Carbon::parse($after))->orderBy('created_at')->limit(20)->get()
            : $this->mine($request)->where('in_bell', true)->orderByDesc('created_at')->limit(50)->get();

        return response()->json(['items' => $rows->map(fn ($r) => Notify::present($r))->values(), ...self::counts($request), 'now' => Carbon::now()->toIso8601String()]);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $this->mine($request)->where('id', $id)->whereNull('read_at')->update(['read_at' => Carbon::now()]);

        return response()->json(self::counts($request));
    }

    public function readAll(Request $request): JsonResponse
    {
        $this->mine($request)->whereNull('read_at')->update(['read_at' => Carbon::now()]);

        return response()->json(self::counts($request));
    }
}
