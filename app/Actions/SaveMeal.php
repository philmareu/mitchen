<?php

namespace App\Actions;

use App\Enums\Meal;
use App\Models\Recipe;
use App\Models\RecipeVariant;
use App\Models\SavedMeal;
use Illuminate\Support\Facades\DB;

/**
 * Saves a meal the cook has again and again: a new one, or changes to one, with its recipes
 * and its own ingredient lines replaced when they're given.
 */
class SaveMeal
{
    /**
     * @param  array{name?: string, meal?: Meal, in_rotation?: bool, hands_on_minutes?: int|null, total_minutes?: int|null, notes?: string|null}  $attributes  Only what's passed changes.
     * @param  list<array{recipe: Recipe, variant?: string|null, is_optional?: bool}>|null  $recipes  The recipes in it, in order; null leaves them as they are.
     * @param  list<array{name: string, quantity?: string|null, is_optional?: bool}>|null  $ingredients  What else it needs; null leaves it as it is.
     */
    public function handle(?SavedMeal $meal, array $attributes, ?array $recipes = null, ?array $ingredients = null): SavedMeal
    {
        return DB::transaction(function () use ($meal, $attributes, $recipes, $ingredients): SavedMeal {
            $meal ??= new SavedMeal;
            $meal->fill($attributes)->save();

            if ($recipes !== null) {
                $meal->recipes()->delete();

                foreach ($recipes as $sort => $part) {
                    $meal->recipes()->create([
                        'recipe_id' => $part['recipe']->id,
                        'variant' => $part['variant'] ?? null,
                        'is_optional' => $part['is_optional'] ?? false,
                        'sort' => $sort,
                    ]);
                }
            }

            if ($ingredients !== null) {
                $meal->ingredients()->delete();

                foreach ($ingredients as $sort => $line) {
                    $meal->ingredients()->create([
                        'name' => $line['name'],
                        'quantity' => filled($line['quantity'] ?? null) ? trim($line['quantity']) : null,
                        'is_optional' => $line['is_optional'] ?? false,
                        'sort' => $sort,
                    ]);
                }
            }

            return $meal->unsetRelation('recipes')->unsetRelation('ingredients');
        });
    }

    /**
     * A recipe that's a meal by itself (beef stew), as a saved meal of that one recipe, so it
     * can be in the rotation. The one there already when there is one.
     */
    public function fromRecipe(Recipe $recipe, ?RecipeVariant $variant = null): SavedMeal
    {
        return SavedMeal::query()->onlyOf($recipe->id)->first() ?? $this->handle(
            null,
            ['name' => $recipe->name, 'meal' => Meal::forCourse($recipe->course), 'in_rotation' => true],
            [['recipe' => $recipe, 'variant' => $variant?->name]],
        );
    }
}
