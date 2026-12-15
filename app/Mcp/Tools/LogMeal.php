<?php

namespace App\Mcp\Tools;

use App\Actions\LogMeal as LogMealAction;
use App\Mcp\Tools\Concerns\PresentsMealPlan;
use App\Models\CookLog;
use App\Models\MealPlanEntry;
use App\Models\SavedMeal;
use App\Models\SavedMealRecipe;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('The cook had one of their meals (list-meals): today unless they say. Its entry on the meal plan for that day is marked as made, and one is added when it wasn\'t planned, so the rotation knows when it was last had. Each of its recipes that was made goes in that recipe\'s cook log (all but the optional ones unless you pass recipes_made); the entries come back as cook_logs, so thoughts and next-time notes can be added with log-cook and the cook_log_id. For a single recipe that isn\'t part of a meal, use log-cook.')]
class LogMeal extends Tool
{
    use PresentsMealPlan;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request, LogMealAction $log): Response|ResponseFactory
    {
        $validated = $request->validate([
            'saved_meal_id' => ['required', 'integer'],
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'recipes_made' => ['nullable', 'array', 'max:50'],
            'recipes_made.*' => ['integer'],
        ]);

        $meal = SavedMeal::query()->with('recipes.recipe.variants')->find($validated['saved_meal_id']);

        if ($meal === null) {
            return Response::error("Saved meal {$validated['saved_meal_id']} was not found. list-meals lists them all.");
        }

        $made = isset($validated['recipes_made']) ? array_values($validated['recipes_made']) : null;
        $inMeal = $meal->recipes->pluck('recipe_id')->all();

        if (($unknown = array_diff($made ?? [], $inMeal)) !== []) {
            return Response::error("{$meal->name} has these recipes: ".($meal->recipes
                ->filter(fn (SavedMealRecipe $part): bool => $part->recipe !== null)
                ->map(fn (SavedMealRecipe $part): string => "{$part->recipe->name} (id {$part->recipe_id})")
                ->join(', ') ?: 'none').'. Not '.implode(', ', $unknown).'. Nothing was saved.');
        }

        $on = isset($validated['date']) ? CarbonImmutable::createFromFormat('!Y-m-d', $validated['date']) : CarbonImmutable::today();
        $logged = $log->handle($meal, $on, $made);

        return Response::structured([
            'entry' => $this->presentPlanEntry(MealPlanEntry::query()->withKitchen()->findOrFail($logged['entry']->id)),
            'cook_logs' => $logged['logs']
                ->map(fn (CookLog $cookLog): array => [
                    'cook_log_id' => $cookLog->id,
                    'recipe_id' => $cookLog->recipe_id,
                    'recipe' => $cookLog->recipe->name,
                    'variant' => $cookLog->variant,
                ])
                ->all(),
        ]);
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'saved_meal_id' => $schema->integer()
                ->description('The meal, by id from list-meals.')
                ->required(),
            'date' => $schema->string()
                ->format('date')
                ->description('The day they had it. Today when left out.'),
            'recipes_made' => $schema->array()
                ->items($schema->integer())
                ->description('The recipe_ids of its recipes that were made, when that isn\'t all but the optional ones: pass [] when none were.'),
        ];
    }
}
