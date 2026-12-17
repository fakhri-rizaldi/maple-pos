<?php

use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\Insights\Params;
use Illuminate\Validation\ValidationException;

it('reads the defaults and a saved change, leaving the rest alone', function () {
    expect(Params::current()->get('forecast.history_weeks'))->toBe(12)->and(Params::current()->get('cards.attach_rate_min'))->toBe(0.5);

    Params::save(['forecast' => ['trend_max' => '1.5'], 'cards' => ['max' => '6'], 'gemini' => ['enabled' => '0']]);

    $p = Params::current();
    expect($p->get('forecast.trend_max'))->toBe(1.5)->and($p->get('cards.max'))->toBe(6)->and($p->get('gemini.enabled'))->toBeFalse()->and($p->get('forecast.trend_min'))->toBe(0.8)
        ->and(AuditLog::where('action', 'settings.changed')->sole()->data['keys'])->toEqualCanonicalizing(['insights.forecast.trend_max', 'insights.cards.max', 'insights.gemini.enabled']);

    Params::save(['cards' => ['max' => 6]]); // nothing changed, nothing logged
    expect(AuditLog::count())->toBe(1);
});

it('refuses values outside their limits and stores nothing', function (array $bad, string $key) {
    expect(fn () => Params::save($bad))->toThrow(function (ValidationException $e) use ($key) {
        expect($e->errors())->toHaveKey($key);
    });
    expect(Setting::where('key', 'insights')->exists())->toBeFalse();
})->with([
    [['forecast' => ['history_weeks' => 3]], 'forecast.history_weeks'],
    [['forecast' => ['trend_min' => 1.1]], 'forecast.trend_min'],
    [['forecast' => ['range_low_pct' => 95]], 'forecast.range_low_pct'],
    [['schedule' => ['weekly_day' => 'someday']], 'schedule.weekly_day'],
    [['schedule' => ['weekly_time' => '25:00']], 'schedule.weekly_time'],
    [['stock' => ['danger_days' => 4]], 'stock.danger_days'], // not below warning (4)
    [['stock' => ['warning_days' => 2]], 'stock.danger_days'],
    [['confidence' => ['medium_max_error_pct' => 10]], 'confidence.medium_max_error_pct'], // not above high (10)
    [['cards' => ['max' => null]], 'cards.max'],
    [['cards' => ['nope' => 1]], 'cards.nope'],
    [['forecast' => ['weight_bands' => [[1, 4, 3], [6, 12, 1]]]], 'forecast.weight_bands'], // gap at week 5
    [['forecast' => ['weight_bands' => [[1, 12, 0]]]], 'forecast.weight_bands'],
    [['forecast' => ['weight_bands' => ['x']]], 'forecast.weight_bands'],
    [['forecast' => ['history_weeks' => 20]], 'forecast.weight_bands'], // bands end at week 12
]);

it('does not know a parameter that is not in the list', fn () => Params::current()->get('cards.nope'))->throws(InvalidArgumentException::class);
