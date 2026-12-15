<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\PresentsMealPlan;
use App\Models\Builders\SavedMealBuilder;
use App\Models\SavedMeal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('The cook\'s meals: what they have again and again, each a named group of recipes and plain ingredients ("Spaghetti night": the sauce recipe, the meatball recipe and spaghetti; "Breakfast for dinner": bacon, eggs and toast, no recipe). The ones in_rotation are their regulars and come first, the one had longest ago leading (last_had, null when never). Each says what it\'s made of (an optional part never counts as missing), how long it takes (hands_on_minutes and total_minutes, its own or worked out from its recipes; null when they don\'t say), how close the kitchen is to it (readiness, missing), what of that isn\'t on the shopping list yet (to_buy) and about what the missing ingredients come to at the store (store_cost: about, in dollars, going by what each cost the last time it was bought and counting whole packs, and no_price_for, the ones never bought with a price; null when there\'s nothing to buy). Plan one with plan-meals (saved_meal_id), mark one as had with log-meal, add or change one with save-meal.')]
#[IsReadOnly]
class ListMeals extends Tool
{
    use PresentsMealPlan;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'in_rotation' => ['nullable', 'boolean'],
        ]);

        $meals = SavedMeal::query()
            ->when(isset($validated['in_rotation']), fn (SavedMealBuilder $query) => $query->where('in_rotation', (bool) $validated['in_rotation']))
            ->withKitchen()
            ->withLastHad()
            ->orderByDesc('in_rotation')
            ->longestSinceHad()
            ->get();

        return Response::structured([
            'meals' => $meals->map($this->presentSavedMeal(...))->values()->all(),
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
            'in_rotation' => $schema->boolean()
                ->description('true for only the regulars, false for only the meals resting outside the rotation. Leave out for all.'),
        ];
    }
}
