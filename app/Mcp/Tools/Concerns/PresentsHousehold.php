<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Household;

trait PresentsHousehold
{
    /**
     * The household's notes and how this week is, with how long ago that was said.
     *
     * @return array{notes: string|null, this_week: array{budget: string, time: string, note: string|null, set_on: string|null, days_ago: int|null, stale: bool}}
     */
    protected function presentHousehold(Household $household): array
    {
        return [
            'notes' => $household->notes,
            'this_week' => [
                'budget' => $household->week_budget->value,
                'time' => $household->week_time->value,
                'note' => $household->week_note,
                'set_on' => $household->week_set_on?->toDateString(),
                'days_ago' => $household->weekSetDaysAgo(),
                'stale' => $household->isWeekStale(),
            ],
        ];
    }
}
