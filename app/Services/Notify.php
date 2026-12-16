<?php

namespace App\Services;

use App\Events\NotificationPushed;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The only way to tell people something. See NotifyEvents for the events and the rules.
 *
 *   Notify::event('opname_waiting', ['title' => 'Stock opname waiting for approval', 'detail' => 'SO-0012 · counted by Budi',
 *       'subject' => 'opname:12', 'action' => ['label' => 'Review', 'url' => '/stock-opname/12']], dedupeKey: 'opname:12');
 *   Notify::done('opname:12'); // the action was taken: it leaves "Needs action" for everyone
 *
 * Payload (anything else is dropped, so nothing sensitive can leak into a row): title, detail, subject, action {label, url}
 * (url must be an internal path), popup_actions [{label, url, method get|post, data?, variant primary|ghost, can?}].
 * Never put phone numbers, PINs or other personal data in the text.
 */
class Notify
{
    public const KEEP_DAYS = 30;

    private static bool $muted = false;

    /** Runs $work without telling anyone: replayed demo sales must not pop up on devices in use. */
    public static function muted(\Closure $work): mixed
    {
        self::$muted = true;
        try {
            return $work();
        } finally {
            self::$muted = false;
        }
    }

    /** Sound and popups are only for items this young (seconds); anything older reaches the bell count silently. Twice the slow poll, so a missed tick is not lost. */
    public const FRESH_SECONDS = 120;

    /** Recipients = active users whose role is ticked + active users holding the acting permission + the Owner for Bell events, once each. Never throws. */
    public static function event(string $key, array $payload, ?string $dedupeKey = null): void
    {
        if (self::$muted) {
            return;
        }
        $actor = Auth::id();
        // Rows and broadcast wait for the surrounding transaction, so nobody hears about an order that rolled back.
        DB::afterCommit(function () use ($key, $payload, $dedupeKey, $actor) {
            try {
                self::deliver($key, $payload, $dedupeKey, $actor);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Run the code that builds and fires a notice so that nothing in it can break the action it belongs to. Inside a business
     * transaction it runs in a savepoint, so a failed query here cannot poison the transaction (Postgres would refuse everything after it).
     */
    public static function safely(\Closure $fire): void
    {
        try {
            DB::transaction($fire);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The action of this subject was taken (opname approved, PIN reset, goods received): drop it from everyone's "Needs action". */
    public static function done(string $subject): void
    {
        if (self::$muted) {
            return;
        }
        DB::afterCommit(function () use ($subject) {
            try {
                $q = DB::table('notifications')->where('subject', $subject)->where('needs_action', true);
                $users = (clone $q)->pluck('notifiable_id')->unique();
                $q->update(['needs_action' => false]);
                $users->each(fn ($id) => self::push((int) $id));
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private static function deliver(string $key, array $payload, ?string $dedupeKey, ?int $actor): void
    {
        $e = NotifyEvents::EVENTS[$key] ?? throw new InvalidArgumentException("Unknown notification event: $key");
        $ticked = NotifyEvents::ticked($key);

        $recipients = User::where('is_active', true)->where(function ($q) use ($e, $ticked) {
            $q->whereHas('roles', fn ($r) => $r->whereIn('name', $ticked));
            $e['permission'] && $q->orWhereHas('roles.permissions', fn ($p) => $p->where('name', $e['permission']))->orWhereHas('permissions', fn ($p) => $p->where('name', $e['permission']));
            $e['how'] === 'Bell' && $q->orWhereHas('roles', fn ($r) => $r->where('name', 'Owner'));
        })->when($e['skip_actor'] && $actor, fn ($q) => $q->whereKeyNot($actor))->get();

        $now = Carbon::now();
        $rows = $recipients->map(function (User $u) use ($key, $e, $payload, $dedupeKey, $now) {
            $see = fn ($need) => $need === null || collect($need)->contains(fn ($p) => $u->can($p));
            $action = self::action($payload['action'] ?? null);
            $action = $action && $see($e['open']) ? $action : null;
            $popupActions = collect($payload['popup_actions'] ?? [])->filter(fn ($a) => $see($a['can'] ?? null))->map(fn ($a) => self::action($a, true))->filter()->values()->all();

            return [
                'id' => (string) Str::uuid(), 'type' => 'event', 'notifiable_type' => $u->getMorphClass(), 'notifiable_id' => $u->id,
                'data' => json_encode([
                    'title' => Str::limit((string) ($payload['title'] ?? $e['label']), 120, ''), 'detail' => Str::limit((string) ($payload['detail'] ?? ''), 200, ''),
                    'tone' => $e['tone'], 'icon' => $e['icon'], 'action' => $action, 'popup_actions' => $popupActions,
                    'sound' => stripos($e['how'], 'sound') !== false, 'popup' => stripos($e['how'], 'popup') !== false,
                ]),
                'event' => $key, 'subject' => isset($payload['subject']) ? Str::limit((string) $payload['subject'], 80, '') : null,
                'dedupe_key' => $dedupeKey === null ? null : Str::limit("$key:$dedupeKey", 120, ''),
                'in_bell' => $e['bell'], 'needs_action' => $e['needs_action'] && $action !== null, 'created_at' => $now, 'updated_at' => $now,
            ];
        });
        if ($rows->isEmpty()) {
            return;
        }

        // The unique index drops a repeat per person; only the rows that really went in are announced.
        DB::table('notifications')->insertOrIgnore($rows->all());
        DB::table('notifications')->whereIn('id', $rows->pluck('id'))->get()
            ->each(fn ($row) => self::push((int) $row->notifiable_id, self::present($row)));
    }

    /** The row is saved already; a broadcast that fails for one person (the poll still delivers) must not skip the next. */
    private static function push(int $userId, ?array $item = null): void
    {
        try {
            event(new NotificationPushed($userId, $item));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Only an internal path is a link; the label is plain text. */
    private static function action(?array $a, bool $popup = false): ?array
    {
        if (! $a || ! is_string($a['url'] ?? null) || ! preg_match('#^/(?!/)#', $a['url']) || ! is_string($a['label'] ?? null)) {
            return null;
        }
        $out = ['label' => Str::limit($a['label'], 40, ''), 'url' => $a['url']];

        return $popup ? $out + ['method' => ($a['method'] ?? 'get') === 'post' ? 'post' : 'get', 'data' => $a['data'] ?? (object) [], 'variant' => ($a['variant'] ?? 'primary') === 'ghost' ? 'ghost' : 'primary'] : $out;
    }

    /** One row as the bell and the popups read it. */
    public static function present(object $row): array
    {
        $d = is_string($row->data) ? json_decode($row->data, true) : $row->data;

        return [
            'id' => $row->id, 'event' => $row->event, 'subject' => $row->subject, 'title' => $d['title'], 'detail' => $d['detail'], 'tone' => $d['tone'], 'icon' => $d['icon'],
            'action' => $d['action'], 'popup_actions' => $d['popup_actions'] ?? [], 'sound' => $d['sound'], 'popup' => $d['popup'],
            'in_bell' => (bool) $row->in_bell, 'needs_action' => (bool) $row->needs_action, 'read' => $row->read_at !== null,
            'created_at' => Carbon::parse($row->created_at)->toIso8601String(),
        ];
    }
}
