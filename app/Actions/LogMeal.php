<?php

namespace App\Actions;

use App\Models\CookLog;
use App\Models\MealPlanEntry;
use App\Models\SavedMeal;
use App\Models\SavedMealRecipe;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The cook had a saved meal. Its entry on the plan for that day is marked as made, and one is
 * added when it wasn't planned (winging it is fine): the made entries are the meal's history,
 * which is what puts the one had longest ago first. Each of its recipes that was made goes in
 * that recipe's cook log.
 */
class LogMeal
{
    public function __construct(private PlanMeal $plan) {}

    /**
     * @param  list<int>|null  $recipeIds  Its recipes that were made, by recipe id; null for all but the optional ones.
     * @param  MealPlanEntry|null  $entry  The entry to mark; null for the first of this meal that day still to be made.
     * @return array{entry: MealPlanEntry, logs: Collection<int, CookLog>} The entry marked as made and the cook log entries added.
     */
    public function handle(SavedMeal $meal, CarbonInterface $on, ?array $recipeIds = null, ?MealPlanEntry $entry = null): array
    {
        return DB::transaction(function () use ($meal, $on, $recipeIds, $entry): array {
            $entry ??= MealPlanEntry::query()
                ->whereBelongsTo($meal)
                ->on($on)
                ->whereNull('made_at')
                ->inOrder()
                ->first()
                ?? $this->plan->handle($on, $meal->meal, $meal);

            $logs = $meal->recipes
                ->filter(fn (SavedMealRecipe $part): bool => $part->recipe !== null
                    && ($recipeIds === null ? ! $part->is_optional : in_array($part->recipe_id, $recipeIds, true)))
                ->toBase()
                ->map(fn (SavedMealRecipe $part): CookLog => $part->recipe->cookLogs()->create([
                    'cooked_on' => $on->toDateString(),
                    'variant' => $part->recipeVariant()?->name,
                ]))
                ->values();

            $entry->markMade();

            return ['entry' => $entry, 'logs' => $logs];
        });
    }
}
