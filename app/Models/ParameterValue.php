<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ParameterValue extends Model
{
    public $timestamps = false;

    protected $fillable = ['group', 'name', 'sort', 'is_active', 'meta'];

    protected $casts = ['is_active' => 'boolean', 'meta' => 'array'];

    /** group => [title, section, where the value is stored as text: [table, column] pairs]. Later features add their own tables here. */
    public const GROUPS = [
        'packaging' => ['Packaging', 'Stock', []],
        'ingredient_category' => ['Ingredient categories', 'Stock', [['ingredients', 'category']]],
        'waste_reason' => ['Waste reasons', 'Stock', [['stock_movements', 'waste_reason']]],
        'opname_reason' => ['Opname difference reasons', 'Stock', [['opname_lines', 'reason']]],
        'table_area' => ['Table areas', 'Sales', [['tables', 'area']]],
        'void_reason' => ['Void and refund reasons', 'Sales', [['order_lines', 'void_reason'], ['payments', 'refund_reason']]],
        'reject_reason' => ['Order reject reasons', 'Sales', [['orders', 'reject_reason']]],
        'mistake_reason' => ['Restaurant mistake reasons', 'Sales', []], // stored prefixed on order_lines.void_reason, so never counted "in use"
        'shift_template' => ['Shift templates', 'Staff', []], // schedules keep the times, not the name, so a template is never "in use"
        'payment_term' => ['Supplier payment terms', 'Purchasing', [['suppliers', 'payment_terms']]],
    ];

    private const DEFAULTS = [
        'packaging' => ['Pack', 'Box', 'Bottle', 'Can', 'Sack', 'Bag', 'Crate', 'Carton'],
        'waste_reason' => ['Spoiled', 'Expired', 'Dropped or spilled', 'Cooking mistake'],
        'opname_reason' => ['Counting error', 'Spillage or breakage', 'Theft or loss', 'Not recorded', 'Other'],
        'void_reason' => ['Wrong item', 'Guest changed mind', 'Out of stock', 'Waited too long', 'Other'],
        'reject_reason' => ['Item sold out', 'Table is wrong', 'Duplicate order', 'Other'],
        'mistake_reason' => ['Wrong item cooked', 'Dropped / damaged', 'Quality issue'],
        'shift_template' => ['08:00–16:00', '12:00–20:00', '16:00–23:00'],
        'payment_term' => ['Cash', 'Transfer · 7 days', 'Transfer · 14 days', 'Transfer · 30 days'],
    ];

    /** Defaults for the lists that are new, plus every distinct value already written on ingredients, tables and suppliers. Idempotent. */
    public static function seedFromData(): void
    {
        foreach (self::DEFAULTS as $group => $names) {
            foreach ($names as $name) {
                self::ensure($group, $name);
            }
        }
        foreach (self::GROUPS as $group => [, , $columns]) {
            foreach ($columns as [$table, $column]) {
                // Reasons are free text on old records; only the lists that were selects or typed fields are back-filled.
                if (in_array($group, ['ingredient_category', 'table_area', 'payment_term'], true)) {
                    // Legacy values with stray spaces would split one value in two: store the trimmed text.
                    DB::table($table)->whereRaw("$column <> btrim($column)")->update([$column => DB::raw("btrim($column)")]);
                    DB::table($table)->whereNotNull($column)->distinct()->pluck($column)->sort()->each(fn ($v) => self::ensure($group, $v));
                }
            }
        }
    }

    public static function ensure(string $group, string $name): void
    {
        $name = trim($name);
        if ($name !== '') {
            self::firstOrCreate(['group' => $group, 'name' => $name], ['sort' => (int) self::where('group', $group)->max('sort') + 1] + ($group === 'payment_term' ? ['meta' => ['days' => self::termDays($name)]] : []));
        }
    }

    /** "08:00–16:00" (or with a hyphen) as ['08:00', '16:00']; null when it is not a shift name. */
    public static function shiftTimes(string $name): ?array
    {
        return preg_match('/^([01]\d|2[0-3]):([0-5]\d)\s*[–-]\s*([01]\d|2[0-3]):([0-5]\d)$/u', trim($name), $m) && "$m[1]:$m[2]" !== "$m[3]:$m[4]" ? ["$m[1]:$m[2]", "$m[3]:$m[4]"] : null;
    }

    /** Days to pay read from a term's name when the term is created ("Transfer · 14 days" is 14; "Cash" or no number is 0). Stored in meta; never parsed at runtime. */
    public static function termDays(string $name): int
    {
        return preg_match('/(\d+)\s*days?\b/i', $name, $m) ? (int) $m[1] : 0;
    }

    /** The stored days of a supplier's term; 0 when the supplier has none. */
    public static function paymentDays(?string $term): int
    {
        return $term ? (int) (self::where(['group' => 'payment_term', 'name' => $term])->first()?->meta['days'] ?? 0) : 0;
    }

    /** Names offered for a new choice; the record's current value stays readable even when it was deactivated since. */
    public static function options(string $group, ?string $current = null): array
    {
        $names = self::where('group', $group)->where('is_active', true)->orderBy('sort')->orderBy('name')->pluck('name');

        return ($current !== null && $current !== '' && ! $names->contains($current) ? $names->push($current) : $names)->values()->all();
    }

    /** Validation: an active value, or the one the record already has. */
    public static function rule(string $group, ?string $current = null): \Closure
    {
        return fn ($attr, $value, $fail) => $value === $current || self::where(['group' => $group, 'name' => $value, 'is_active' => true])->exists() || $fail('Pick a value from Parameters.');
    }

    /** How many records carry each value (name => count), for the Used in column and the delete guard. */
    public static function usage(string $group): array
    {
        $counts = [];
        foreach (self::GROUPS[$group][2] as [$table, $column]) {
            foreach (DB::table($table)->whereNotNull($column)->groupBy($column)->selectRaw("$column as v, count(*) as n")->pluck('n', 'v') as $v => $n) {
                $counts[$v] = ($counts[$v] ?? 0) + $n;
            }
        }

        return $counts;
    }
}
