<?php

namespace App\Mcp\Tools;

use App\Actions\SaveMeal as SaveMealAction;
use App\Enums\Meal;
use App\Mcp\Tools\Concerns\ChecksNewNames;
use App\Mcp\Tools\Concerns\PresentsMealPlan;
use App\Models\Ingredient;
use App\Models\Recipe;
use App\Models\RecipeVariant;
use App\Models\SavedMeal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(<<<'TEXT'
    Add one of the cook's meals, or change one with its meal_id from list-meals, once the cook agrees to what you read back. A meal is what they have together, kept by name: recipes (by recipe_id, made as a variant when it says so) and plain ingredients that no recipe covers (the spaghetti, the bacon and eggs). Mark a part optional when it's only there sometimes ("maybe potatoes"): it never counts as missing. A meal can be a single recipe (beef stew), so it can be in the rotation, or have no recipe at all.

    Only what you pass changes, except that recipes and ingredients each replace the whole list when passed. in_rotation makes it one of the regulars (it is unless you say otherwise); false rests it without deleting it.
    TEXT)]
class SaveMeal extends Tool
{
    use ChecksNewNames;
    use PresentsMealPlan;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request, SaveMealAction $save): Response|ResponseFactory
    {
        $validated = $request->validate([
            'meal_id' => ['nullable', 'integer'],
            'name' => ['required_without:meal_id', 'nullable', 'string', 'max:255'],
            'usually_for' => ['nullable', Rule::enum(Meal::class)],
            'in_rotation' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'hands_on_minutes' => ['nullable', 'integer', 'min:1', 'max:'.Recipe::MAX_MINUTES],
            'total_minutes' => ['nullable', 'integer', 'min:1', 'max:'.Recipe::MAX_MINUTES],
            'recipes' => ['nullable', 'array', 'max:20'],
            'recipes.*.recipe_id' => ['required', 'integer'],
            'recipes.*.variant' => ['nullable', 'string', 'max:255'],
            'recipes.*.optional' => ['nullable', 'boolean'],
            'ingredients' => ['nullable', 'array', 'max:50'],
            'ingredients.*.name' => ['required', 'string', 'max:255'],
            'ingredients.*.quantity' => ['nullable', 'string', 'max:100'],
            'ingredients.*.optional' => ['nullable', 'boolean'],
            ...$this->newIngredientRules(),
        ]);

        $meal = isset($validated['meal_id']) ? SavedMeal::query()->find($validated['meal_id']) : null;

        if (isset($validated['meal_id']) && $meal === null) {
            return Response::error("Saved meal {$validated['meal_id']} was not found. list-meals lists them all.");
        }

        if (filled($validated['name'] ?? null)) {
            $sameName = SavedMeal::query()->named($validated['name'])->when($meal !== null, fn ($query) => $query->whereKeyNot($meal->id))->first();

            if ($sameName !== null) {
                return Response::error("There's already a meal named {$sameName->name} (id {$sameName->id}). Pass its meal_id to change it, or use another name. Nothing was saved.");
            }
        }

        $recipes = array_key_exists('recipes', $validated) && $validated['recipes'] !== null ? $this->recipes(array_values($validated['recipes'])) : null;

        if (is_string($recipes)) {
            return Response::error($recipes.' Nothing was saved.');
        }

        $ingredients = isset($validated['ingredients']) ? array_values($validated['ingredients']) : null;

        $stop = $this->stopForNames($this->newIngredientsToCheck(array_column($ingredients ?? [], 'name'), $validated['new_ingredients'] ?? []));

        if ($stop !== null) {
            return Response::error($stop);
        }

        $added = collect($ingredients ?? [])
            ->pluck('name')
            ->filter(fn (string $name): bool => Ingredient::query()->named($name)->doesntExist())
            ->values();

        $meal = $save->handle(
            $meal,
            [
                ...filled($validated['name'] ?? null) ? ['name' => $validated['name']] : [],
                ...isset($validated['usually_for']) ? ['meal' => Meal::from($validated['usually_for'])] : [],
                ...isset($validated['in_rotation']) ? ['in_rotation' => (bool) $validated['in_rotation']] : [],
                ...array_key_exists('notes', $validated) ? ['notes' => filled($validated['notes']) ? trim($validated['notes']) : null] : [],
                ...array_key_exists('hands_on_minutes', $validated) ? ['hands_on_minutes' => $validated['hands_on_minutes']] : [],
                ...array_key_exists('total_minutes', $validated) ? ['total_minutes' => $validated['total_minutes']] : [],
            ],
            $recipes,
            $ingredients === null ? null : array_map(fn (array $line): array => [
                'name' => $line['name'],
                'quantity' => $line['quantity'] ?? null,
                'is_optional' => (bool) ($line['optional'] ?? false),
            ], $ingredients),
        );

        return Response::structured([
            'meal' => $this->presentSavedMeal(SavedMeal::query()->withKitchen()->withLastHad()->findOrFail($meal->id)),
            'new_ingredients' => $added->all(),
        ]);
    }

    /**
     * The recipes as SaveMeal takes them, or why they can't be used.
     *
     * @param  list<array{recipe_id: int, variant?: string|null, optional?: bool|null}>  $parts
     * @return list<array{recipe: Recipe, variant: string|null, is_optional: bool}>|string
     */
    private function recipes(array $parts): array|string
    {
        $found = Recipe::query()->with('variants')->findMany(array_column($parts, 'recipe_id'))->keyBy('id');
        $recipes = [];

        foreach ($parts as $part) {
            $recipe = $found->get($part['recipe_id']);

            if ($recipe === null) {
                return "Recipe {$part['recipe_id']} was not found. what-to-cook lists them all.";
            }

            $variant = filled($part['variant'] ?? null)
                ? $recipe->variants->first(fn (RecipeVariant $variant): bool => mb_strtolower($variant->name) === mb_strtolower(trim($part['variant'])))
                : null;

            if (filled($part['variant'] ?? null) && $variant === null) {
                return $recipe->variants->isEmpty()
                    ? "{$recipe->name} has no variants."
                    : "{$recipe->name} has these variants: ".$recipe->variants->pluck('name')->join(', ').'.';
            }

            $recipes[] = ['recipe' => $recipe, 'variant' => $variant?->name, 'is_optional' => (bool) ($part['optional'] ?? false)];
        }

        return $recipes;
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'meal_id' => $schema->integer()
                ->description('The meal to change, by id from list-meals. Leave out to add one.'),
            'name' => $schema->string()
                ->description('What the cook calls it: "Spaghetti night". Required for a new meal.'),
            'usually_for' => $schema->string()
                ->enum(Meal::class)
                ->description('The meal it\'s usually for. Dinner unless you say.'),
            'in_rotation' => $schema->boolean()
                ->description('One of the regulars. false rests it without deleting it.'),
            'notes' => $schema->string()
                ->description('Anything worth remembering about it.'),
            'hands_on_minutes' => $schema->integer()
                ->min(1)
                ->description('How long the whole meal keeps the cook busy, in minutes. Only for a meal with no recipes, or when its recipes\' times don\'t add up to it: left out, list-meals adds up the recipes\'.'),
            'total_minutes' => $schema->integer()
                ->min(1)
                ->description('How long from starting to the table, in minutes. Left out, it\'s the longest of its recipes\'.'),
            'recipes' => $schema->array()
                ->items($schema->object([
                    'recipe_id' => $schema->integer()->description('The recipe, by id from what-to-cook or get-recipe.')->required(),
                    'variant' => $schema->string()->description('The recipe\'s variant to make, by name. Leave out for the recipe as written.'),
                    'optional' => $schema->boolean()->description('Only made sometimes: it never counts as missing.'),
                ]))
                ->description('The recipes in it, in order. Replaces the ones it has.'),
            'ingredients' => $schema->array()
                ->items($schema->object([
                    'name' => $schema->string()->description('The ingredient, by its catalog name when the catalog has it (list-inventory).')->required(),
                    'quantity' => $schema->string()->description('How much, the way a recipe would say it: "1 lb", "6 slices".'),
                    'optional' => $schema->boolean()->description('Only there sometimes ("maybe potatoes"): it never counts as missing.'),
                ]))
                ->description('What it needs that isn\'t in one of its recipes. Replaces the ones it has.'),
            'new_ingredients' => $this->newIngredientsSchema($schema),
        ];
    }
}
