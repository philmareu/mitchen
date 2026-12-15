<?php

namespace App\Actions;

use App\Enums\IngredientCategory;
use App\Models\Ingredient;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\RecipeVariant;
use App\Models\SavedMeal;
use App\Models\ShoppingListItem;
use App\Support\Quantity;
use Illuminate\Support\Collection;

class AddToShoppingList
{
    /**
     * Put something on the list once: if it's already there and not bought yet, that entry is
     * kept (with the new quantity, when one is given) rather than added twice.
     *
     * With no quantity given or on the entry, a core ingredient with a stock target gets what
     * it takes to be back at it (Ingredient::restockAmount()).
     */
    public function handle(Ingredient|string $item, ?string $quantity = null, ?IngredientCategory $category = null): ShoppingListItem
    {
        $name = $item instanceof Ingredient ? $item->name : trim($item);
        $quantity = filled($quantity) ? trim($quantity) : null;

        $entry = ShoppingListItem::query()
            ->toBuy()
            ->named($name)
            ->first()
            ?? new ShoppingListItem(['name' => $name, 'category' => $category ?? IngredientCategory::Other]);

        if ($quantity === null && blank($entry->quantity)) {
            $ingredient = $item instanceof Ingredient ? $item : Ingredient::query()->named($name)->first();
            $quantity = $ingredient?->restockAmount()?->format();
        }

        if ($quantity !== null) {
            $entry->quantity = $quantity;
        }

        $entry->save();

        return $entry;
    }

    /**
     * Add some of a recipe's ingredients, with the amount it calls for when that's an amount
     * Mitchen can read ("2 cups", scaled with the recipe), and none for "to taste".
     *
     * @param  list<int>  $lineIds  Its ingredient lines to add (Recipe::linesFor() the variant).
     * @return list<string> The names added.
     */
    public function fromRecipe(Recipe $recipe, array $lineIds, float $scale = 1, ?RecipeVariant $variant = null): array
    {
        return $recipe->linesFor($variant)
            ->whereIn('id', $lineIds)
            ->map(fn (RecipeIngredient $line): string => $this->handle($line->ingredient ?? $line->name, $line->measuredQuantity($scale)?->format())->name)
            ->values()
            ->all();
    }

    /**
     * What the planned meals still to be made are missing that isn't on the shopping list
     * (RecipeShortfall::toBuy()), one row per ingredient: the meals it's for and how much they
     * call for together, when every amount can be read and added up.
     *
     * @param  iterable<MealPlanEntry>  $entries  Loaded with MealPlanEntry::KITCHEN.
     * @return Collection<string, array{key: string, name: string, item: Ingredient|string, quantity: string|null, for: non-empty-list<string>}>
     */
    public function planNeeds(iterable $entries): Collection
    {
        $needs = [];

        foreach ($entries as $entry) {
            if (! $entry->isToMake()) {
                continue;
            }

            foreach ($entry->linesToBuy() as $line) {
                $key = (string) ($line->ingredient_id ?? mb_strtolower($line->name));

                $needs[$key] ??= ['key' => $key, 'name' => $line->name, 'item' => $line->ingredient ?? $line->name, 'amounts' => [], 'for' => []];
                $needs[$key]['amounts'][] = $line->measuredQuantity($entry->scale);
                $needs[$key]['for'][] = $entry->title().' ('.$entry->slot().')';
            }
        }

        return collect($needs)->map(fn (array $need): array => [
            'key' => $need['key'],
            'name' => $need['name'],
            'item' => $need['item'],
            'quantity' => $this->total($need['amounts'])?->format(),
            'for' => array_values(array_unique($need['for'])),
        ]);
    }

    /**
     * Add what the planned meals are missing (planNeeds()), all of it or only some.
     *
     * @param  iterable<MealPlanEntry>  $entries
     * @param  list<string>|null  $only  Keys of planNeeds() to add; null for all.
     * @return list<string> The names added.
     */
    public function fromPlan(iterable $entries, ?array $only = null): array
    {
        return $this->planNeeds($entries)
            ->filter(fn (array $need): bool => $only === null || in_array($need['key'], $only, true))
            ->map(fn (array $need): string => $this->handle($need['item'], $need['quantity'])->name)
            ->values()
            ->all();
    }

    /**
     * Add what a saved meal is missing, as if it were planned for today: each ingredient once,
     * with what its recipes call for added up.
     *
     * @param  SavedMeal  $meal  Loaded with SavedMeal::KITCHEN.
     * @return list<string> The names added.
     */
    public function fromMeal(SavedMeal $meal): array
    {
        return $this->fromPlan([
            (new MealPlanEntry(['planned_on' => today()->toDateString(), 'meal' => $meal->meal]))->setRelation('savedMeal', $meal)->setRelation('recipe', null),
        ]);
    }

    /**
     * Amounts added up; null when one of them isn't an amount or they don't convert.
     *
     * @param  list<Quantity|null>  $amounts
     */
    private function total(array $amounts): ?Quantity
    {
        $total = array_shift($amounts);

        foreach ($amounts as $amount) {
            $total = $amount === null ? null : $total?->plus($amount);
        }

        return $total;
    }

    /**
     * Add every ingredient on the restock list that isn't on the shopping list yet. Not the ones
     * the cook makes: restocking those is making a batch.
     *
     * @return list<string> The names added.
     */
    public function restockList(): array
    {
        return Ingredient::query()
            ->needsRestock()
            ->storeBought()
            ->notOnShoppingList()
            ->with('inventoryItems')
            ->orderBy('name')
            ->get()
            ->map(fn (Ingredient $ingredient): string => $this->handle($ingredient)->name)
            ->all();
    }
}
