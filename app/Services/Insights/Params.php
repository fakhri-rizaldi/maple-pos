<?php

namespace App\Services\Insights;

use App\Models\Setting;
use App\Services\Audit;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The Insights parameters (INSIGHTS-FORMULAS §13), kept in one setting, `insights`. A run takes one Params object and keeps its values,
 * so a change made while it runs waits for the next one.
 */
class Params
{
    public const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /** key => [default, rules]; the default's type is the type of the value. */
    private const KEYS = [
        'schedule.weekly_day' => ['monday', 'in:monday,tuesday,wednesday,thursday,friday,saturday,sunday'],
        'schedule.weekly_time' => ['05:00', 'date_format:H:i'],
        'forecast.history_weeks' => [12, 'integer|between:4,52'],
        'forecast.weight_bands' => [[[1, 4, 3], [5, 8, 2], [9, 12, 1]], 'array'], // [from week, to week, weight]; checked in bands()
        'forecast.trend_window_weeks' => [4, 'integer|between:1,12'],
        'forecast.trend_min' => [0.8, 'numeric|between:0.5,1|lte:forecast.trend_max'],
        'forecast.trend_max' => [1.2, 'numeric|between:1,2'],
        'forecast.horizon_days' => [14, 'integer|between:7,28'],
        'forecast.accuracy_weeks' => [8, 'integer|between:4,26'],
        'forecast.range_low_pct' => [10, 'integer|between:1,49|lt:forecast.range_high_pct'],
        'forecast.range_high_pct' => [90, 'integer|between:51,99'],
        'forecast.range_min_samples' => [4, 'integer|between:2,20'],
        'forecast.min_history_weeks' => [4, 'integer|between:2,12'],
        'heatmap.weeks' => [12, 'integer|between:4,52'],
        'heatmap.levels' => [5, 'integer|between:3,7'],
        'staff.cashier_capacity_per_hour' => [20, 'integer|between:1,200'],
        'staff.kitchen_capacity_per_hour' => [15, 'integer|between:1,200'],
        'staff.min_cashier' => [1, 'integer|between:0,10'],
        'staff.min_kitchen' => [1, 'integer|between:0,10'],
        'staff.min_surplus_to_flag' => [1, 'integer|between:1,5'],
        'staff.max_rows' => [4, 'integer|between:1,10'],
        'prep.min_days_new_menu' => [7, 'integer|between:1,28'],
        'stock.danger_days' => [2, 'integer|between:0,30|lt:stock.warning_days'],
        'stock.warning_days' => [4, 'integer|between:1,60'],
        'cards.max' => [4, 'integer|between:1,8'],
        'cards.attach_rate_min' => [0.5, 'numeric|between:0.1,0.95'],
        'cards.attach_min_orders' => [30, 'integer|between:5,500'],
        'cards.attach_window_days' => [30, 'integer|between:7,90'],
        'cards.attach_uplift' => [0.2, 'numeric|between:0,1'],
        'cards.margin_drop_pct' => [20, 'integer|between:5,90'],
        'cards.margin_compare_days' => [30, 'integer|between:7,90'],
        'cards.deviation_pct' => [15, 'integer|between:5,100'],
        'confidence.high_min_weeks' => [8, 'integer|between:4,52'],
        'confidence.high_max_error_pct' => [10, 'integer|between:1,50'],
        'confidence.medium_max_error_pct' => [20, 'integer|max:100|gt:confidence.high_max_error_pct'],
        'gemini.enabled' => [true, 'boolean'],
        'gemini.timeout_seconds' => [30, 'integer|between:5,120'],
        'gemini.max_retries' => [2, 'integer|between:0,5'],
        'gemini.max_input_tokens' => [4000, 'integer|between:500,32000'],
    ];

    private array $values = [];

    /** @param  array<string, array<string, mixed>>  $over  group => [key => value]; everything else keeps its default */
    public function __construct(array $over = [])
    {
        foreach (self::KEYS as $key => [$default]) {
            Arr::set($this->values, $key, Arr::get($over, $key, $default));
        }
    }

    public static function current(): self
    {
        return new self(Setting::get('insights', []));
    }

    public function get(string $key): mixed
    {
        return isset(self::KEYS[$key]) ? Arr::get($this->values, $key) : throw new InvalidArgumentException("Unknown insights parameter $key");
    }

    /** @return array<string, array<string, mixed>> group => [key => value] */
    public function all(): array
    {
        return $this->values;
    }

    /** The limits of the Settings form: key => [default, min, max]; min and max are null for a value that is not a number. @return array<string, array{default: mixed, min: float|null, max: float|null}> */
    public static function fields(): array
    {
        return array_map(function ($row) {
            preg_match('/(?:between:([\d.]+),|max:)([\d.]+)/', $row[1], $m);

            return ['default' => $row[0], 'min' => is_numeric($m[1] ?? '') ? (float) $m[1] : null, 'max' => isset($m[2]) ? (float) $m[2] : null];
        }, self::KEYS);
    }

    /**
     * Checks and stores changed values, audited. Keys left out keep their value; errors are keyed `group.key`.
     *
     * @param  array<string, array<string, mixed>>  $changes
     *
     * @throws ValidationException
     */
    public static function save(array $changes): void
    {
        $old = self::current()->all();
        $new = $old;
        foreach ($changes as $group => $values) {
            foreach (is_array($values) ? $values : ['' => null] as $k => $v) {
                isset(self::KEYS["$group.$k"]) || throw ValidationException::withMessages(["$group.$k" => 'Unknown parameter.']);
                $new[$group][$k] = $v;
            }
        }
        $rules = array_map(fn ($r) => ['required', ...explode('|', $r[1])], self::KEYS);
        $names = collect(self::KEYS)->map(fn ($r, $key) => str_replace('_', ' ', explode('.', $key)[1]))->all();
        Validator::make($new, $rules, [], $names)
            ->after(fn ($v) => ! $v->errors()->hasAny(['forecast.history_weeks', 'forecast.weight_bands']) && ($error = self::bands($new['forecast']['weight_bands'], (int) $new['forecast']['history_weeks'])) && $v->errors()->add('forecast.weight_bands', $error))
            ->validate();

        $changed = [];
        foreach (self::KEYS as $key => [$default]) {
            $value = Arr::get($new, $key);
            $value = match (true) {
                is_int($default) => (int) $value,
                is_float($default) => (float) $value,
                is_bool($default) => (bool) $value,
                is_array($default) => array_map(fn ($b) => [(int) $b[0], (int) $b[1], $b[2] + 0], array_values($value)),
                default => $value,
            };
            Arr::set($new, $key, $value);
            $value == Arr::get($old, $key) || $changed[] = "insights.$key";
        }
        if ($changed) {
            Setting::put('insights', $new);
            Audit::log('settings.changed', null, ['keys' => $changed]);
        }
    }

    /** The bands must give every week of the history one weight: a gap would silently drop those weeks. */
    private static function bands(array $bands, int $weeks): ?string
    {
        $next = 1;
        foreach ($bands as $b) {
            if (! is_array($b) || ! array_is_list($b) || count($b) !== 3 || array_filter($b, 'is_numeric') !== $b || $b[0] != $next || $b[1] < $b[0] || $b[1] != (int) $b[1] || $b[2] <= 0) {
                return 'Give each band as from week, to week and a weight above 0, starting at week 1 without gaps.';
            }
            $next = (int) $b[1] + 1;
        }

        return $next > $weeks ? null : "The weights must cover all $weeks weeks of history.";
    }
}
