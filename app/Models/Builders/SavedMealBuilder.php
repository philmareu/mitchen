<?php

namespace App\Models\Builders;

use App\Models\SavedMeal;
use Illuminate\Database\Eloquent\Builder;

/**
 * @extends Builder<SavedMeal>
 */
class SavedMealBuilder extends Builder
{
    public function named(string $name): static
    {
        return $this->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))]);
    }

    /**
     * The regulars.
     */
    public function inRotation(): static
    {
        return $this->where('in_rotation', true);
    }

    /**
     * With the last day each was had, as `last_had_on`: its latest entry on the plan marked as made.
     */
    public function withLastHad(): static
    {
        return $this->withMax(['entries as last_had_on' => fn (MealPlanEntryBuilder $query) => $query->made()], 'planned_on');
    }

    /**
     * The order to suggest them in: never had first, then longest since. Needs withLastHad().
     */
    public function longestSinceHad(): static
    {
        return $this->orderBy('last_had_on')->orderBy('name');
    }

    /**
     * With what it takes to say what each is missing.
     */
    public function withKitchen(): static
    {
        return $this->with(SavedMeal::KITCHEN);
    }

    /**
     * Meals that are one recipe and nothing else: what "Add to rotation" on a recipe makes.
     */
    public function onlyOf(int $recipeId): static
    {
        return $this
            ->whereHas('recipes', fn (Builder $query) => $query->where('recipe_id', $recipeId))
            ->has('recipes', '=', 1)
            ->doesntHave('ingredients');
    }
}
