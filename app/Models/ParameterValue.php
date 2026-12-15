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
        'payment_term' => ['Supplier payment terms', 'Purchasing', [['suppliers', 'payment_terms']]],
    ];

    private const DEFAULTS = [
        'packaging' => ['Pack', 'Box', 'Bottle', 'Can', 'Sack', 'Bag', 'Crate', 'Carton'],
        'waste_reason' => ['Spoiled', 'Expired', 'Dropped or spilled', 'Cooking mistake'],
        'opname_reason' => ['Counting error', 'Spillage or breakage', 'Theft or loss', 'Not recorded', 'Other'],
        'void_reason' => ['Wrong item', 'Guest changed mind', 'Out of stock', 'Waited too long', 'Other'],
        'reject_reason' => ['Item sold out', 'Table is wrong', 'Duplicate order', 'Other'],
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
                    DB::table($table)->whereNotNull($column)->distinct()->pluck($column)->sort()->each(fn ($v) => self::ensure($group, $v));
                }
            }
        }
    }

    public static function ensure(string $group, string $name): void
    {
        $name = trim($name);
        if ($name !== '') {
            self::firstOrCreate(['group' => $group, 'name' => $name], ['sort' => (int) self::where('group', $group)->max('sort') + 1]);
        }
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
