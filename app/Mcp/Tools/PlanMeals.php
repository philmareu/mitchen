<?php

namespace App\Mcp\Tools;

use App\Actions\PlanMeal;
use App\Enums\Meal;
use App\Mcp\Tools\Concerns\PresentsMealPlan;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\RecipeVariant;
use App\Models\SavedMeal;
use App\Support\PrepPlan;
use App\Support\PrepTask;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(<<<'TEXT'
    Change the meal plan, once the cook agrees to what you read back. meals adds entries (date, meal, and a saved_meal_id from list-meals, a recipe_id, or just a name such as "Leftovers") or, with an entry_id from get-meal-plan, changes that entry: only what you pass changes, so it can move to another day or meal, switch variant or scale, or tick off the recipes' own prep tasks (prep_done). remove takes entries off the plan. A meal can have several entries (tacos, rice, a salsa).

    Each saved entry comes back with what it's missing and the prep it needs with the day to do it, so you can tell the cook what picking it takes. Nothing is saved when anything can't be.
    TEXT)]
class PlanMeals extends Tool
{
    use PresentsMealPlan;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request, PlanMeal $plan): Response|ResponseFactory
    {
        $validated = $request->validate([
            'meals' => ['nullable', 'array', 'max:60'],
            'meals.*.entry_id' => ['nullable', 'integer'],
            'meals.*.date' => ['required_without:meals.*.entry_id', 'nullable', 'date_format:Y-m-d'],
            'meals.*.meal' => ['required_without:meals.*.entry_id', 'nullable', Rule::enum(Meal::class)],
            'meals.*.recipe_id' => ['nullable', 'integer'],
            'meals.*.saved_meal_id' => ['nullable', 'integer'],
            'meals.*.name' => ['nullable', 'string', 'max:255'],
            'meals.*.variant' => ['nullable', 'string', 'max:255'],
            'meals.*.scale' => ['nullable', 'numeric', 'min:0.1', 'max:10'],
            'meals.*.note' => ['nullable', 'string', 'max:1000'],
            'meals.*.prep_done' => ['nullable', 'array', 'max:20'],
            'meals.*.prep_done.*' => ['string', 'max:1000'],
            'remove' => ['nullable', 'array', 'max:60'],
            'remove.*' => ['integer'],
        ]);

        $meals = array_values($validated['meals'] ?? []);
        $remove = array_values($validated['remove'] ?? []);

        if ($meals === [] && $remove === []) {
            return Response::error('Pass meals to add or change, or remove. Nothing was saved.');
        }

        $existing = MealPlanEntry::query()
            ->with(['recipe.variants', 'savedMeal.recipes.recipe'])
            ->findMany([...$remove, ...array_filter(array_column($meals, 'entry_id'))])
            ->keyBy('id');

        $entryOf = fn (array $meal): ?MealPlanEntry => isset($meal['entry_id']) ? $existing->get($meal['entry_id']) : null;

        foreach ($meals as $meal) {
            $problem = in_array($meal['entry_id'] ?? null, $remove, true)
                ? "Entry {$meal['entry_id']} can't be changed and removed at once."
                : $this->problemWith($meal, $entryOf($meal));

            if ($problem !== null) {
                return Response::error($problem.' Nothing was saved.');
            }
        }

        if (($unknown = array_diff($remove, $existing->keys()->all())) !== []) {
            return Response::error('There is no meal plan entry '.implode(', ', $unknown).'. get-meal-plan lists them. Nothing was saved.');
        }

        $saved = DB::transaction(function () use ($meals, $remove, $entryOf, $plan): array {
            MealPlanEntry::query()->whereKey($remove)->delete();

            return array_map(fn (array $meal): int => $this->save($meal, $entryOf($meal), $plan)->id, $meals);
        });

        $entries = MealPlanEntry::query()->withKitchen()->findMany($saved)->sortBy(fn (MealPlanEntry $entry): int|false => array_search($entry->id, $saved, true));

        return Response::structured([
            'planned' => $entries
                ->map(fn (MealPlanEntry $entry): array => [
                    ...$this->presentPlanEntry($entry),
                    'prep' => PrepPlan::forEntry($entry)->map(fn (PrepTask $task): array => $this->presentPrepTask($task))->all(),
                ])
                ->values()
                ->all(),
            'removed' => $existing->only($remove)->map(fn (MealPlanEntry $entry): string => $entry->title().' ('.$entry->planned_on->toDateString().')')->values()->all(),
        ]);
    }

    /**
     * Why a meal can't be saved as sent; null when it can.
     *
     * @param  array<string, mixed>  $meal
     */
    private function problemWith(array $meal, ?MealPlanEntry $entry): ?string
    {
        if (isset($meal['entry_id']) && $entry === null) {
            return "There is no meal plan entry {$meal['entry_id']}. get-meal-plan lists them.";
        }

        if (isset($meal['recipe_id'], $meal['saved_meal_id'])) {
            return 'An entry is a saved meal or a recipe, not both: pass saved_meal_id or recipe_id.';
        }

        $recipe = isset($meal['recipe_id']) ? Recipe::query()->with('variants')->find($meal['recipe_id']) : $entry?->recipe;
        $savedMeal = isset($meal['saved_meal_id']) ? SavedMeal::query()->with('recipes.recipe')->find($meal['saved_meal_id']) : $entry?->savedMeal;
        $named = filled($meal['name'] ?? null);

        if (isset($meal['recipe_id']) && $recipe === null) {
            return "Recipe {$meal['recipe_id']} was not found. what-to-cook lists them all.";
        }

        if (isset($meal['saved_meal_id']) && $savedMeal === null) {
            return "Saved meal {$meal['saved_meal_id']} was not found. list-meals lists them all.";
        }

        if ($entry === null && $recipe === null && $savedMeal === null && ! $named) {
            return 'Each new meal needs a saved_meal_id, a recipe_id, or a name for something that isn\'t either.';
        }

        if (isset($meal['saved_meal_id']) || ($named && ! isset($meal['recipe_id']))) {
            // A saved meal or words take the place of a recipe.
            $recipe = null;
        }

        if (isset($meal['recipe_id']) || ($named && ! isset($meal['saved_meal_id']))) {
            $savedMeal = null;
        }

        if (filled($meal['variant'] ?? null) && $this->variant($recipe, $meal['variant']) === null) {
            return match (true) {
                $recipe === null => 'A variant needs a recipe.',
                $recipe->variants->isEmpty() => "{$recipe->name} has no variants.",
                default => "{$recipe->name} has these variants: ".$recipe->variants->pluck('name')->join(', ').'.',
            };
        }

        $what = $recipe ?? $savedMeal;
        $tasks = array_column($what?->prepAhead() ?? [], 'task');
        $unknown = array_udiff($meal['prep_done'] ?? [], $tasks, fn (string $a, string $b): int => mb_strtolower(trim($a)) <=> mb_strtolower(trim($b)));

        if ($unknown !== []) {
            return $tasks === []
                ? ($what === null ? 'Only a recipe or a saved meal has prep tasks to tick off.' : "{$what->name} has nothing to do ahead. Thawing is recorded with update-kitchen.")
                : "{$what->name} has these to do ahead: ".implode('; ', $tasks).'. Thawing is recorded with update-kitchen.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $meal
     */
    private function save(array $meal, ?MealPlanEntry $entry, PlanMeal $plan): MealPlanEntry
    {
        $recipe = isset($meal['recipe_id']) ? Recipe::query()->findOrFail($meal['recipe_id']) : null;
        $savedMeal = isset($meal['saved_meal_id']) ? SavedMeal::query()->findOrFail($meal['saved_meal_id']) : null;

        if ($entry === null) {
            $entry = $plan->handle(
                CarbonImmutable::createFromFormat('!Y-m-d', $meal['date']),
                Meal::from($meal['meal']),
                $recipe ?? $savedMeal ?? trim((string) $meal['name']),
                $meal['variant'] ?? null,
                (float) ($meal['scale'] ?? 1),
                $meal['note'] ?? null,
            );
        } else {
            $entry = $plan->change($entry, [
                ...isset($meal['date']) ? ['planned_on' => CarbonImmutable::createFromFormat('!Y-m-d', $meal['date'])] : [],
                ...isset($meal['meal']) ? ['meal' => Meal::from($meal['meal'])] : [],
                ...match (true) {
                    $recipe !== null => ['recipe_id' => $recipe->id, 'saved_meal_id' => null],
                    $savedMeal !== null => ['recipe_id' => null, 'saved_meal_id' => $savedMeal->id],
                    filled($meal['name'] ?? null) => ['recipe_id' => null, 'saved_meal_id' => null, 'name' => trim($meal['name'])],
                    default => [],
                },
                ...array_key_exists('variant', $meal) ? ['variant' => $meal['variant']] : [],
                ...isset($meal['scale']) ? ['scale' => (float) $meal['scale']] : [],
                ...array_key_exists('note', $meal) ? ['note' => filled($meal['note']) ? trim($meal['note']) : null] : [],
            ]);
        }

        foreach ($meal['prep_done'] ?? [] as $task) {
            $entry->markPrepDone($task);
        }

        return $entry;
    }

    private function variant(?Recipe $recipe, string $name): ?RecipeVariant
    {
        return $recipe?->variants->first(fn (RecipeVariant $variant): bool => mb_strtolower($variant->name) === mb_strtolower(trim($name)));
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'meals' => $schema->array()
                ->items($schema->object([
                    'entry_id' => $schema->integer()->description('An entry to change, from get-meal-plan. Leave out to add one.'),
                    'date' => $schema->string()->format('date')->description('The day. Required for a new entry.'),
                    'meal' => $schema->string()->enum(Meal::class)->description('Which meal. other is anything else: a snack, a dessert, a batch made ahead. Required for a new entry.'),
                    'saved_meal_id' => $schema->integer()->description('One of the cook\'s meals, by id from list-meals: planned as one entry with all its recipes.'),
                    'recipe_id' => $schema->integer()->description('The recipe, by id from what-to-cook or get-recipe.'),
                    'name' => $schema->string()->description('Words instead of a saved meal or a recipe: "Leftovers", "Out for pizza".'),
                    'variant' => $schema->string()->description('The recipe\'s variant to make, by name. Leave out for the recipe as written.'),
                    'scale' => $schema->number()->min(0.1)->max(10)->description('How much to make: 0.5 halves it, 2 doubles it.'),
                    'note' => $schema->string()->description('A note for the day: "Use up the rice".'),
                    'prep_done' => $schema->array()->items($schema->string())->description('The recipes\' own ahead-of-time tasks (do_ahead in get-meal-plan) the cook has done, as written.'),
                ]))
                ->description('Entries to add, or to change when they have an entry_id.'),
            'remove' => $schema->array()
                ->items($schema->integer())
                ->description('The entry_ids to take off the plan.'),
        ];
    }
}
