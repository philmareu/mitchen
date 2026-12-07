<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\PresentsKitchen;
use App\Models\Ingredient;
use App\Models\Recipe;
use App\Models\ShoppingListItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Core ingredients to restock: low, out, down to their restock point, or not stocked at all. Each shows what\'s left, how much to buy to be back at its stock target (to_buy; null when the cook hasn\'t set one) and whether it\'s on the shopping list: "to_buy", "in_cart" (ticked off, not put away yet) or null. add-to-shopping-list with restock_list: true adds the ones that aren\'t, with that amount. A homemade one (homemade: true) is made, not bought: to_buy is null, to_make says how much, and made_from is its recipe with how close the kitchen is to making a batch (readiness, missing). Offer to plan a batch (plan-meals, meal other) rather than putting it on the shopping list.')]
#[IsReadOnly]
class RestockList extends Tool
{
    use PresentsKitchen;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): ResponseFactory
    {
        $ingredients = Ingredient::query()
            ->needsRestock()
            ->with(['inventoryItems', 'shoppingListItems', ...array_map(fn (string $relation): string => "madeFrom.{$relation}", Recipe::KITCHEN)])
            ->orderBy('name')
            ->get();

        return Response::structured([
            'ingredients' => $ingredients->map(fn (Ingredient $ingredient): array => [
                ...$this->presentIngredient($ingredient),
                'to_buy' => $ingredient->isHomemade() ? null : $ingredient->restockAmount()?->format(),
                'to_make' => $ingredient->isHomemade() ? (($ingredient->restockAmount() ?? $ingredient->batch)->format() ?: null) : null,
                'made_from' => $this->presentMaking($ingredient),
                'shopping_list' => match (true) {
                    $ingredient->shoppingListItems->contains(fn (ShoppingListItem $entry): bool => $entry->bought_at === null) => 'to_buy',
                    $ingredient->isOnShoppingList() => 'in_cart',
                    default => null,
                },
            ])->all(),
        ]);
    }

    /**
     * A homemade ingredient's recipe, with whether the kitchen has what a batch takes.
     *
     * @return array{recipe_id: int, recipe: string, variant: string|null, readiness: string, missing: string|null}|null
     */
    private function presentMaking(Ingredient $ingredient): ?array
    {
        $shortfall = $ingredient->makingShortfall();

        return $shortfall === null ? null : [
            ...$this->presentMadeFrom($ingredient),
            'readiness' => $shortfall->readiness()->value,
            'missing' => $shortfall->describe() ?: null,
        ];
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
