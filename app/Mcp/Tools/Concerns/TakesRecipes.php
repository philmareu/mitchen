<?php

namespace App\Mcp\Tools\Concerns;

use App\Actions\PrepareRecipeDraft;
use App\Enums\Course;
use App\Enums\Diet;
use App\Enums\IngredientCategory;
use App\Enums\Protein;
use App\Models\Recipe;
use App\Support\RecipeDraft;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;

/**
 * A whole recipe as an assistant sends it (add-recipe, update-recipe), which PrepareRecipeDraft
 * checks against the catalog and the kitchen's equipment.
 */
trait TakesRecipes
{
    use ChecksNewNames;

    /**
     * @return array<string, mixed>
     */
    protected function recipeRules(): array
    {
        $category = ['nullable', Rule::enum(IngredientCategory::class)];

        return [
            'name' => ['required', 'string', 'max:255'],
            'source' => ['nullable', 'string', 'max:255'],
            'cuisine' => ['nullable', 'string', 'max:100'],
            'course' => ['nullable', Rule::enum(Course::class)],
            'protein' => ['nullable', Rule::enum(Protein::class)],
            'diets' => ['nullable', 'array'],
            'diets.*' => [Rule::enum(Diet::class)],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:50'],
            'servings' => ['nullable', 'integer', 'min:1', 'max:999'],
            'hands_on_minutes' => ['nullable', 'integer', 'min:1', 'max:'.Recipe::MAX_MINUTES],
            'total_minutes' => ['nullable', 'integer', 'min:1', 'max:'.Recipe::MAX_MINUTES],
            'ingredients' => ['nullable', 'array', 'max:100'],
            'ingredients.*.name' => ['required', 'string', 'max:255'],
            'ingredients.*.quantity' => ['nullable', 'string', 'max:100'],
            'ingredients.*.note' => ['nullable', 'string', 'max:255'],
            'ingredients.*.optional' => ['nullable', 'boolean'],
            'ingredients.*.category' => $category,
            'substitutes' => ['nullable', 'array', 'max:50'],
            'substitutes.*.instead_of' => ['required', 'string', 'max:255'],
            'substitutes.*.use' => ['required', 'array', 'min:1', 'max:20'],
            'substitutes.*.use.*.name' => ['required', 'string', 'max:255'],
            'substitutes.*.use.*.quantity' => ['nullable', 'string', 'max:100'],
            'substitutes.*.use.*.category' => $category,
            'substitutes.*.note' => ['nullable', 'string', 'max:255'],
            'variants' => ['nullable', 'array', 'max:20'],
            'variants.*.name' => ['required', 'string', 'max:255'],
            'variants.*.notes' => ['nullable', 'string', 'max:5000'],
            'variants.*.changes' => ['nullable', 'array', 'max:50'],
            'variants.*.changes.*.name' => ['required', 'string', 'max:255'],
            'variants.*.changes.*.quantity' => ['nullable', 'string', 'max:100'],
            'variants.*.changes.*.note' => ['nullable', 'string', 'max:255'],
            'variants.*.changes.*.optional' => ['nullable', 'boolean'],
            'variants.*.changes.*.leave_out' => ['nullable', 'boolean'],
            'variants.*.changes.*.category' => $category,
            'equipment' => ['nullable', 'array', 'max:50'],
            'equipment.*' => ['string', 'max:255'],
            'steps' => ['nullable', 'array', 'max:100'],
            'steps.*' => ['string', 'max:5000'],
            'prep_ahead' => ['nullable', 'array', 'max:20'],
            'prep_ahead.*.task' => ['required', 'string', 'max:1000'],
            'prep_ahead.*.days_before' => ['nullable', 'integer', 'min:0', 'max:'.Recipe::MAX_DAYS_BEFORE],
            'notes' => ['nullable', 'string', 'max:5000'],
            ...$this->newIngredientRules(),
            ...$this->equipmentNotInKitchenRules(),
        ];
    }

    /**
     * The validated recipe as a draft, or why it can't be saved.
     *
     * @param  array<string, mixed>  $validated
     * @param  list<string>  $equipmentBefore  Equipment the recipe already calls for, which isn't asked about again.
     */
    protected function draft(array $validated, PrepareRecipeDraft $prepare, array $equipmentBefore = []): RecipeDraft|string
    {
        $draft = $prepare->handle($validated);

        return match (true) {
            $draft->isEmpty() => 'A recipe needs ingredients or steps. Nothing was saved.',
            count($draft->substitutes) < count($validated['substitutes'] ?? []) => 'Each substitute\'s instead_of must name one of the recipe\'s ingredients exactly as written in ingredients. Nothing was saved.',
            default => $this->stopForNames(
                $this->newIngredientsToCheck($draft->ingredientNames(), array_values($validated['new_ingredients'] ?? [])),
                $this->equipmentNotInKitchenToCheck($draft->equipment, [...array_values($validated['equipment_not_in_kitchen'] ?? []), ...$equipmentBefore]),
            ) ?? $draft,
        };
    }

    /**
     * @return array<string, Type>
     */
    protected function recipeSchema(JsonSchema $schema): array
    {
        $quantity = fn () => $schema->string()->description('As the recipe says it: "2 cups", "1½ tsp", "1 (15 oz) can", "a pinch", "to taste". Leave out when there\'s no amount.');
        $name = fn () => $schema->string()->description('The ingredient alone, in sentence case ("Yellow onion"), without the amount or preparation.')->required();
        $category = fn () => $schema->string()->enum(IngredientCategory::class)->description('The aisle, for an ingredient new to the catalog.');

        return [
            'name' => $schema->string()
                ->description('The recipe\'s name as written, else a short plain name for the dish.')
                ->required(),
            'source' => $schema->string()
                ->description('Where it\'s from: the web page\'s URL, a book, a person ("Grandma Rose").'),
            'cuisine' => $schema->string()
                ->description('The cuisine in a word or two ("Italian", "Tex-Mex"), spelled like the cuisines the cook\'s recipes already use (what-to-cook lists them). Leave out when it isn\'t from any particular one.'),
            'course' => $schema->string()
                ->enum(Course::class)
                ->description('What part of a meal it is. sauce covers salsas, dressings and spice mixes; bread covers tortillas and biscuits.'),
            'protein' => $schema->string()
                ->enum(Protein::class)
                ->description('Its main protein; leave out for a dish without one. beans covers lentils.'),
            'diets' => $schema->array()
                ->items($schema->string()->enum(Diet::class))
                ->description('Only diets every ingredient clearly allows as written.'),
            'tags' => $schema->array()
                ->items($schema->string())
                ->description('The cook\'s own labels ("weeknight", "holiday"). Only ones the cook gives or the recipe already has.'),
            'servings' => $schema->integer()
                ->min(1)
                ->description('How many it serves or makes ("makes 2 dozen" is 24). Leave out when it doesn\'t say.'),
            'hands_on_minutes' => $schema->integer()
                ->min(1)
                ->description('How long it keeps the cook busy, in minutes: the card\'s prep or active time. When the card doesn\'t say, give your estimate from the steps and tell the cook it\'s one.'),
            'total_minutes' => $schema->integer()
                ->min(1)
                ->description('How long from starting to the table, in minutes, with simmering, baking, resting or a slow cooker\'s hours counted. Not the days ahead: those go in prep_ahead.'),
            'ingredients' => $schema->array()
                ->items($schema->object([
                    'quantity' => $quantity(),
                    'name' => $name(),
                    'note' => $schema->string()->description('Preparation or size: "diced", "softened", "large".'),
                    'optional' => $schema->boolean()->description('true when the recipe says it\'s optional or for garnish.'),
                    'category' => $category(),
                ]))
                ->description('In the recipe\'s order.'),
            'substitutes' => $schema->array()
                ->items($schema->object([
                    'instead_of' => $schema->string()->description('The ingredient it replaces, named exactly as in ingredients.')->required(),
                    'use' => $schema->array()->items($schema->object([
                        'quantity' => $quantity(),
                        'name' => $name(),
                        'category' => $category(),
                    ]))->required(),
                    'note' => $schema->string()->description('How to use it: "stir and let it sit 5 minutes".'),
                ]))
                ->description('Only alternatives the recipe gives.'),
            'variants' => $schema->array()
                ->items($schema->object([
                    'name' => $schema->string()->description('Short, as the recipe calls it: "Hot", "Blueberry".')->required(),
                    'notes' => $schema->string()->description('Anything else it changes, such as in the method.'),
                    'changes' => $schema->array()->items($schema->object([
                        'quantity' => $quantity(),
                        'name' => $schema->string()->description('An ingredient the recipe has, named exactly as in ingredients, or a new one.')->required(),
                        'note' => $schema->string()->description('Preparation or size: "diced", "seeded".'),
                        'optional' => $schema->boolean()->description('true when it\'s optional in this variant.'),
                        'leave_out' => $schema->boolean()->description('true when this variant goes without that ingredient.'),
                        'category' => $category(),
                    ])),
                ])),
            'equipment' => $schema->array()
                ->items($schema->string())
                ->description('Equipment not every kitchen has, in the kitchen\'s names when it has them.'),
            'steps' => $schema->array()
                ->items($schema->string())
                ->description('The method, one step per entry, in the recipe\'s own words.'),
            'prep_ahead' => $schema->array()
                ->items($schema->object([
                    'task' => $schema->string()->description('What to do, in the recipe\'s words: "Brine the chicken", "Soak the beans overnight".')->required(),
                    'days_before' => $schema->integer()->min(0)->description('How many days before it\'s cooked: 1 for the day or night before, 0 for earlier the same day (the slow cooker goes on in the morning).'),
                ]))
                ->description('What the recipe has to be started ahead for: brining, marinating, soaking, dough that rests overnight, a slow cooker started in the morning. The meal plan turns each into a task on the right day. Not thawing or shopping: Mitchen works those out from the kitchen.'),
            'notes' => $schema->string()
                ->description('Tips that aren\'t steps: "Freezes well".'),
            'new_ingredients' => $this->newIngredientsSchema($schema),
            'equipment_not_in_kitchen' => $this->equipmentNotInKitchenSchema($schema),
        ];
    }
}
