<?php

namespace App\Actions;

use App\Enums\Budget;
use App\Enums\TimeToCook;
use App\Models\Household;

class UpdateHousehold
{
    /**
     * Change what's known about the household, only what's passed. Saying anything about the
     * week (budget, time or its note), even the same thing again, makes today the day it was
     * said, so a setting that's confirmed isn't stale.
     *
     * @param  array{notes?: string|null, week_budget?: Budget, week_time?: TimeToCook, week_note?: string|null}  $changes
     */
    public function handle(array $changes): Household
    {
        $household = Household::current();

        foreach (['notes', 'week_note'] as $text) {
            if (array_key_exists($text, $changes)) {
                $household->{$text} = filled($changes[$text]) ? trim($changes[$text]) : null;
            }
        }

        if (isset($changes['week_budget'])) {
            $household->week_budget = $changes['week_budget'];
        }

        if (isset($changes['week_time'])) {
            $household->week_time = $changes['week_time'];
        }

        if (array_intersect(['week_budget', 'week_time', 'week_note'], array_keys($changes)) !== []) {
            $household->week_set_on = today();
        }

        $household->save();

        return $household;
    }
}
