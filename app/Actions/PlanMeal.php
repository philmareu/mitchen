<?php

namespace App\Actions;

use App\Enums\Meal;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\SavedMeal;
use Carbon\CarbonInterface;

/**
 * Puts something on the meal plan: a recipe (as a variant, scaled), a saved meal or just
 * words, added after whatever that day's meal already has.
 */
class PlanMeal
{
    public function handle(
        CarbonInterface $on,
        Meal $meal,
        Recipe|SavedMeal|string $what,
        ?string $variant = null,
        float $scale = 1,
        ?string $note = null,
    ): MealPlanEntry {
        return MealPlanEntry::create([
            'planned_on' => $on->toDateString(),
            'meal' => $meal,
            'recipe_id' => $what instanceof Recipe ? $what->id : null,
            'saved_meal_id' => $what instanceof SavedMeal ? $what->id : null,
            'name' => is_string($what) ? $what : null,
            'variant' => $variant,
            'scale' => $scale,
            'note' => filled($note) ? trim($note) : null,
            'sort' => $this->nextSort($on, $meal),
        ]);
    }

    /**
     * Change an entry, moving it to the end of another day's meal when the day or meal changes.
     *
     * @param  array{planned_on?: CarbonInterface, meal?: Meal, recipe_id?: int|null, saved_meal_id?: int|null, name?: string|null, variant?: string|null, scale?: float, note?: string|null}  $changes
     */
    public function change(MealPlanEntry $entry, array $changes): MealPlanEntry
    {
        $on = $changes['planned_on'] ?? $entry->planned_on;
        $meal = $changes['meal'] ?? $entry->meal;

        if (! $on->isSameDay($entry->planned_on) || $meal !== $entry->meal) {
            $changes['sort'] = $this->nextSort($on, $meal);
        }

        $changed = fn (string $key): bool => array_key_exists($key, $changes) && $changes[$key] !== $entry->getAttribute($key);

        if ($changed('recipe_id') || $changed('saved_meal_id')) {
            // Another recipe's or meal's tasks and cook log aren't this one's.
            $entry->prep_done = null;
            $entry->made_at = null;
            $entry->cookLog()->dissociate();
            $entry->unsetRelation('recipe');
            $entry->unsetRelation('savedMeal');
        }

        $entry->fill([...$changes, 'planned_on' => $on->toDateString()])->save();

        return $entry;
    }

    private function nextSort(CarbonInterface $on, Meal $meal): int
    {
        return (int) MealPlanEntry::query()->inSlot($on, $meal)->max('sort') + 1;
    }
}
