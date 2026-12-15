<?php

use App\Actions\LogMeal;
use App\Enums\Meal;
use App\Enums\Sourcing;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\SavedMeal;
use App\Models\ShoppingListItem;
use App\Support\StoreCost;

// A Monday, so the days of the week in the tests are known.
beforeEach(fn () => $this->travelTo('2026-12-07 09:00'));

/**
 * A recipe with these ingredient lines (name => quantity), none of them in the kitchen.
 *
 * @param  array<string, string|null>  $ingredients
 */
function calling(string $name, array $ingredients): Recipe
{
    $recipe = Recipe::factory()->create(['name' => $name]);

    foreach (array_keys($ingredients) as $sort => $ingredient) {
        $recipe->ingredients()->create(['name' => $ingredient, 'quantity' => $ingredients[$ingredient], 'sort' => $sort]);
    }

    return $recipe;
}

/**
 * About what the recipe's missing ingredients come to at the store.
 */
function costOf(Recipe $recipe, float $scale = 1): StoreCost
{
    return Recipe::query()->with([...Recipe::KITCHEN, ...Recipe::PRICES])->findOrFail($recipe->id)->shortfall()->storeCost($scale);
}

it('counts as many of what was bought last time as the recipe takes', function (string $needs, string $bought, float $cost) {
    $recipe = calling('Chili', ['Ground beef' => $needs]);
    paid('Ground beef', $bought, 9.98);

    expect(costOf($recipe))
        ->amount()->toBe($cost)
        ->priced->toBe(['Ground beef'])
        ->unpriced->toBe([]);
})->with([
    'less than a pack' => ['1 lb', '2 lb', 9.98],
    'exactly a pack' => ['2 lb', '2 lb', 9.98],
    'more than a pack' => ['3 lb', '2 lb', 19.96],
    'in another unit that converts' => ['40 oz', '2 lb', 19.96],
    'a count against a count' => ['7', '3', 29.94],
    'an amount that doesn\'t compare with what was bought' => ['2 cups', '2 lb', 9.98],
    'no amount' => ['to taste', '2 lb', 9.98],
    'bought with no amount' => ['3 lb', 'low', 9.98],
]);

it('goes by the latest price paid and names what has never had one', function () {
    $recipe = calling('Tacos', ['Ground beef' => '1 lb', 'Cilantro' => '1 bunch', 'Limes' => '2']);
    paid('Ground beef', '1 lb', 4.99);
    paid('Ground beef', '1 lb', 5.49);
    // Bought since, but the receipt line had no price.
    paid('Ground beef', '1 lb', null);
    paid('Limes', '6', null);

    expect(costOf($recipe))
        ->amount()->toBe(5.49)
        ->unpriced->toBe(['Cilantro', 'Limes'])
        ->label()->toBe('About $5, plus Cilantro and Limes')
        ->toArray()->toBe(['about' => 5.49, 'no_price_for' => ['Cilantro', 'Limes']]);
});

it('scales what the recipe takes before counting packs', function () {
    $recipe = calling('Chili', ['Ground beef' => '1 lb']);
    paid('Ground beef', '1 lb', 5);

    expect(costOf($recipe, 3)->amount())->toBe(15.0)
        ->and(costOf($recipe, 0.5)->amount())->toBe(5.0);
});

it('leaves out what\'s on hand, optional, homemade or ripening, and counts what\'s on the shopping list already', function () {
    $recipe = calling('Tacos', ['Ground beef' => '1 lb', 'Salsa' => '1 cup', 'Avocados' => '2', 'Tortillas' => '8', 'Onion' => '1']);
    $recipe->ingredients()->create(['name' => 'Cotija', 'is_optional' => true]);

    foreach (['Ground beef' => 5.0, 'Salsa' => 4.0, 'Avocados' => 3.0, 'Tortillas' => 2.5, 'Onion' => 1.0, 'Cotija' => 6.0] as $name => $price) {
        paid($name, '1 pack', $price);
    }

    Ingredient::query()->named('Salsa')->sole()->update(['sourcing' => Sourcing::Homemade]);
    InventoryItem::factory()->for(Ingredient::query()->named('Avocados')->sole())->create(['quantity' => '2', 'ready_on' => '2026-12-09']);
    InventoryItem::factory()->for(Ingredient::query()->named('Onion')->sole())->create(['quantity' => '3']);
    ShoppingListItem::factory()->create(['name' => 'Tortillas']);

    expect(costOf($recipe))
        ->priced->toBe(['Ground beef', 'Tortillas'])
        ->amount()->toBe(7.5);
});

it('has nothing to say when there\'s nothing to buy', function () {
    $recipe = calling('Toast', ['Bread' => '2 slices']);
    InventoryItem::factory()->for(Ingredient::query()->named('Bread')->sole())->create(['quantity' => '1 loaf']);

    expect(costOf($recipe))
        ->isNothing()->toBeTrue()
        ->amount()->toBeNull()
        ->label()->toBeNull()
        ->toArray()->toBeNull();
});

it('says about what it comes to', function (float $known, array $priced, array $unpriced, ?string $label) {
    expect((new StoreCost($known, $priced, $unpriced))->label())->toBe($label);
})->with([
    'rounded to the dollar' => [12.49, ['Beef'], [], 'About $12'],
    'next to nothing' => [0.79, ['Limes'], [], 'Under $1'],
    'one with no price' => [12.5, ['Beef'], ['Cilantro'], 'About $13, plus Cilantro'],
    'many with no price' => [1250.0, ['Beef'], ['Cilantro', 'Limes', 'Cotija'], 'About $1,250, plus 3 with no price yet'],
    'no price at all' => [0, [], ['Cilantro'], 'No price yet'],
    'nothing to buy' => [0, [], [], null],
]);

it('adds up what a meal\'s recipes both call for before counting packs', function () {
    $night = spaghettiNight();
    // The sauce takes a pound and the meatballs half a pound more.
    paid('Ground beef', '1 lb', 5);
    paid('Crushed tomatoes', '1 can', 2.25);

    expect(SavedMeal::query()->withKitchen()->findOrFail($night->id)->storeCost())
        ->amount()->toBe(12.25)
        ->unpriced->toBe(['Spaghetti'])
        ->label()->toBe('About $12, plus Spaghetti');
});

it('counts an ingredient two planned meals need once, for what they take together, and leaves out a meal that\'s made', function () {
    $night = spaghettiNight();
    $chili = calling('Chili', ['Ground beef' => '8 oz', 'Kidney beans' => '2 cans']);
    $burgers = calling('Burgers', ['Ground beef' => '1 lb']);
    paid('Ground beef', '1 lb', 5);
    paid('Kidney beans', '1 can', 1.5);
    paid('Crushed tomatoes', '1 can', 2.25);
    paid('Spaghetti', '1 lb', 1.75);

    MealPlanEntry::factory()->for($night)->on('2026-12-08')->create(['recipe_id' => null]);
    $doubled = MealPlanEntry::factory()->for($chili)->on('2026-12-09')->create(['scale' => 2]);
    MealPlanEntry::factory()->words('Leftovers')->on('2026-12-10')->create();
    app(LogMeal::class)->handle($night, today());
    MealPlanEntry::factory()->for($burgers)->on('2026-12-06', Meal::Dinner)->create();

    $entries = MealPlanEntry::query()->withKitchen()->inOrder()->get();

    // Ground beef: 1½ lb for spaghetti night and 1 lb for the doubled chili is 3 packs. The
    // chili's 4 cans of beans, a can of tomatoes and a pound of spaghetti make up the rest.
    expect(StoreCost::forEntries($entries))
        ->amount()->toBe(25.0)
        ->priced->toBe(['Ground beef', 'Crushed tomatoes', 'Spaghetti', 'Kidney beans'])
        ->and($entries->firstWhere('id', $doubled->id)->storeCost()->amount())->toBe(11.0);
});
