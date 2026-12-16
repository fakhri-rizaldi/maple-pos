<?php

namespace App\Services\Insights;

use App\Services\OpeningHours;

/** Busy hours (INSIGHTS-FORMULAS §6): the average number of orders made per weekday and hour. Hours after midnight belong to the business day they continue. */
class Heatmap
{
    /** @return array<int, array<int, float>> ISO weekday => clock hour => average orders; hours without orders are left out */
    public static function averages(Forecast $f): array
    {
        $days = array_filter($f->days, fn ($d) => $d['week'] <= $f->p->get('heatmap.weeks'));
        $count = array_count_values(array_column($days, 'dow'));
        $avg = [];
        foreach ($f->hourly as $h) {
            if ($dow = $days[$h->day]['dow'] ?? null) {
                $avg[$dow][$h->hour] = ($avg[$dow][$h->hour] ?? 0) + $h->orders / $count[$dow];
            }
        }

        return $avg;
    }

    /** The grid of the page: a row per weekday, a column per opening hour. An average needs every weekday once, so one whole week. */
    public static function grid(Forecast $f): array
    {
        if ($f->weeks < 1) {
            return ['missing' => ['reason' => 'not_enough_history', 'weeks_needed' => 1], 'weeks' => 0, 'levels' => $f->p->get('heatmap.levels'), 'hours' => [], 'rows' => []];
        }
        $avg = self::averages($f);
        $hours = OpeningHours::hours();
        $open = array_unique(array_column($f->days, 'dow'));
        $cells = [];
        foreach ($open as $dow) {
            foreach ($hours as $h) {
                $cells["$dow:$h"] = $avg[$dow][$h] ?? 0.0;
            }
        }
        $levels = self::levels($cells, $f->p->get('heatmap.levels'));
        $rows = [];
        for ($dow = 1; $dow <= 7; $dow++) {
            $isOpen = in_array($dow, $open, true);
            $rows[] = ['weekday' => $dow, 'open' => $isOpen, 'cells' => $isOpen ? array_map(fn ($h) => ['orders' => round($cells["$dow:$h"], 2), 'level' => $levels["$dow:$h"]], $hours) : []];
        }

        return ['missing' => null, 'weeks' => min($f->weeks, $f->p->get('heatmap.weeks')), 'levels' => $f->p->get('heatmap.levels'), 'hours' => $hours, 'rows' => $rows];
    }

    /**
     * Quantile groups 0 … $levels − 1. Equal values share a group and the busiest value is always in the highest; a cell without orders is 0.
     *
     * @param  array<string, float>  $cells
     * @return array<string, int>
     */
    public static function levels(array $cells, int $levels): array
    {
        $n = count($cells);

        return array_map(fn ($v) => $v <= 0 ? 0 : (int) ceil($levels * count(array_filter($cells, fn ($c) => $c <= $v)) / $n) - 1, $cells);
    }
}
