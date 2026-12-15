<?php

namespace App\Mcp\Tools\Concerns;

use App\Enums\PrepKind;
use App\Models\MealPlanEntry;
use App\Models\RecipeIngredient;
use App\Models\SavedMeal;
use App\Models\SavedMealRecipe;
use App\Support\PrepTask;

/**
 * How the tools show the meal plan to an assistant: a planned meal with what its recipe or
 * saved meal is missing, a prep task with the day to do it, and a saved meal with its parts.
 */
trait PresentsMealPlan
{
    /**
     * @return array{entry_id: int, date: string, meal: string, name: string, recipe_id: int|null, saved_meal_id: int|null, parts: string|null, variant: string|null, scale: float, hands_on_minutes: int|null, total_minutes: int|null, note: string|null, made: bool, readiness: string|null, missing: string|null, store_cost: array{about: float|null, no_price_for: list<string>}|null}
     */
    protected function presentPlanEntry(MealPlanEntry $entry): array
    {
        $shortfall = $entry->isToMake() ? $entry->shortfall() : null;

        return [
            'entry_id' => $entry->id,
            'date' => $entry->planned_on->toDateString(),
            'meal' => $entry->meal->value,
            'name' => $entry->title(),
            'recipe_id' => $entry->recipe_id,
            'saved_meal_id' => $entry->saved_meal_id,
            // What a saved meal is made of, in a line.
            'parts' => $entry->savedMeal?->describeParts() ?: null,
            'variant' => $entry->recipeVariant()?->name,
            'scale' => $entry->scale,
            'hands_on_minutes' => $entry->recipe->hands_on_minutes ?? $entry->savedMeal?->handsOnMinutes(),
            'total_minutes' => $entry->recipe->total_minutes ?? $entry->savedMeal?->totalMinutes(),
            'note' => $entry->note,
            'made' => $entry->isMade(),
            'readiness' => $shortfall?->readiness()->value,
            'missing' => $shortfall?->describe() ?: null,
            'store_cost' => $shortfall === null ? null : $entry->storeCost()->toArray(),
        ];
    }

    /**
     * A saved meal with its recipes and own ingredients, how close the kitchen is to it and
     * when it was last had.
     *
     * @param  SavedMeal  $meal  Loaded with SavedMeal::KITCHEN.
     * @return array<string, mixed>
     */
    protected function presentSavedMeal(SavedMeal $meal): array
    {
        $shortfall = $meal->shortfall();

        return [
            'id' => $meal->id,
            'name' => $meal->name,
            'usually_for' => $meal->meal->value,
            'in_rotation' => $meal->in_rotation,
            'last_had' => $meal->lastHadOn()?->toDateString(),
            'recipes' => $meal->recipes
                ->filter(fn (SavedMealRecipe $part): bool => $part->recipe !== null)
                ->toBase()
                ->map(fn (SavedMealRecipe $part): array => [
                    'recipe_id' => $part->recipe_id,
                    'name' => $part->recipe->name,
                    'variant' => $part->recipeVariant()?->name,
                    'optional' => $part->is_optional,
                ])
                ->values()
                ->all(),
            'ingredients' => $meal->ingredients
                ->toBase()
                ->map(fn (RecipeIngredient $line): array => [
                    'name' => $line->name,
                    'quantity' => $line->quantity,
                    'optional' => $line->is_optional,
                    'on_hand' => $line->availability()->value,
                ])
                ->values()
                ->all(),
            'hands_on_minutes' => $meal->handsOnMinutes(),
            'total_minutes' => $meal->totalMinutes(),
            'notes' => $meal->notes,
            'readiness' => $shortfall->readiness()->value,
            'missing' => $shortfall->describe() ?: null,
            'to_buy' => $shortfall->toBuy()->map(fn (RecipeIngredient $line): string => $line->name)->values()->all(),
            'store_cost' => $meal->storeCost()->toArray(),
        ];
    }

    /**
     * @return array{on: string, due: string, overdue: bool, kind: string, task: string, detail: string|null, problem: string|null, done: bool, recipe_id: int|null, variant: string|null, for: array{entry_id: int, name: string, date: string, meal: string}}
     */
    protected function presentPrepTask(PrepTask $task): array
    {
        return [
            'on' => $task->on()->toDateString(),
            'due' => $task->due->toDateString(),
            'overdue' => $task->isOverdue(),
            'kind' => $task->kind->value,
            'task' => $task->task,
            'detail' => $task->detail,
            'problem' => $task->problem,
            'done' => $task->isDone,
            // The recipe to make a batch from, for something homemade.
            'recipe_id' => $task->kind === PrepKind::Make ? $task->ingredient?->made_from_recipe_id : null,
            'variant' => $task->kind === PrepKind::Make ? $task->ingredient?->made_from_variant : null,
            'for' => [
                'entry_id' => $task->entry->id,
                'name' => $task->entry->title(),
                'date' => $task->entry->planned_on->toDateString(),
                'meal' => $task->entry->meal->value,
            ],
        ];
    }
}
