<?php

namespace App\Models\Builders;

use App\Enums\Meal;
use App\Models\MealPlanEntry;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * @extends Builder<MealPlanEntry>
 */
class MealPlanEntryBuilder extends Builder
{
    /**
     * Planned for a day from the first to the last, both included.
     */
    public function between(CarbonInterface $from, CarbonInterface $to): static
    {
        return $this
            ->whereDate('planned_on', '>=', $from->toDateString())
            ->whereDate('planned_on', '<=', $to->toDateString());
    }

    public function on(CarbonInterface $day): static
    {
        return $this->whereDate('planned_on', $day->toDateString());
    }

    public function inSlot(CarbonInterface $day, Meal $meal): static
    {
        return $this->on($day)->where('meal', $meal->value);
    }

    /**
     * Recipes still to be made, today or later.
     */
    public function toMake(): static
    {
        return $this
            ->whereNotNull('recipe_id')
            ->whereNull('cook_log_id')
            ->whereDate('planned_on', '>=', today()->toDateString());
    }

    /**
     * By day, then the order within the meal. The meals of a day are put in order in PHP (Meal::rank()).
     */
    public function inOrder(): static
    {
        return $this->orderBy('planned_on')->orderBy('sort')->orderBy('id');
    }

    /**
     * With what it takes to say what each recipe is missing and what to do ahead.
     */
    public function withKitchen(): static
    {
        return $this->with(MealPlanEntry::KITCHEN);
    }
}
