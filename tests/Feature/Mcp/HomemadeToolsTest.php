<?php

use App\Enums\Sourcing;
use App\Enums\StorageLocation;
use App\Mcp\Servers\MitchenServer;
use App\Mcp\Tools\AddToShoppingList;
use App\Mcp\Tools\GetMealPlan;
use App\Mcp\Tools\GetRecipe;
use App\Mcp\Tools\LogCook;
use App\Mcp\Tools\RestockList;
use App\Mcp\Tools\UpdateIngredient;
use App\Models\CookLog;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\ShoppingListItem;
use App\Models\User;
use Illuminate\Testing\Fluent\AssertableJson;

beforeEach(function () {
    // A Monday.
    $this->travelTo('2026-12-07 09:00');

    $this->cook = User::factory()->create();
});

/**
 * Fresh salsa with a Hot variant, and Hot salsa in the catalog, not homemade yet.
 *
 * @return array{Recipe, Ingredient}
 */
function salsaAndHotSalsa(): array
{
    $salsa = Recipe::factory()->create(['name' => 'Fresh salsa']);
    $salsa->variants()->create(['name' => 'Hot']);

    return [$salsa, Ingredient::factory()->core()->create(['name' => 'Hot salsa'])];
}

it('makes an ingredient homemade from a recipe\'s variant, with what a batch makes and how long it sits', function () {
    [$salsa, $hot] = salsaAndHotSalsa();

    MitchenServer::actingAs($this->cook)
        ->tool(UpdateIngredient::class, ['ingredient' => 'hot salsa', 'recipe_id' => $salsa->id, 'variant' => 'hot', 'batch' => 'a pint', 'ready_days' => 2])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('ingredient.homemade', true)
            ->where('ingredient.made_from', ['recipe_id' => $salsa->id, 'recipe' => 'Fresh salsa', 'variant' => 'Hot'])
            ->where('ingredient.batch', '1 pint')
            ->where('ingredient.lead_time', 'homemade, about 2 days')
            ->etc());

    expect($hot->fresh())
        ->sourcing->toBe(Sourcing::Homemade)
        ->made_from_variant->toBe('Hot')
        ->lead_days->toBe(2);
});

it('changes only what it\'s given about a homemade ingredient, and takes it all off when the cook buys it again', function () {
    $onions = homemadeStaple();

    MitchenServer::actingAs($this->cook)
        ->tool(UpdateIngredient::class, ['ingredient' => 'Pickled red onions', 'batch' => '2 pints', 'ready_days' => 0])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('ingredient.made_from.recipe_id', $onions->made_from_recipe_id)
            ->where('ingredient.batch', '2 pints')
            ->where('ingredient.lead_time', 'homemade')
            ->etc());

    MitchenServer::actingAs($this->cook)
        ->tool(UpdateIngredient::class, ['ingredient' => 'Pickled red onions', 'homemade' => false])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('ingredient.homemade', false)
            ->where('ingredient.made_from', null)
            ->where('ingredient.batch', null)
            ->where('ingredient.lead_time', null)
            ->etc());

    expect($onions->fresh()->sourcing)->toBe(Sourcing::Grocery);
});

it('saves nothing about making an ingredient that can\'t be used', function (Closure $arguments, string $error) {
    [$salsa, $hot] = salsaAndHotSalsa();
    Ingredient::factory()->homemade()->create(['name' => 'Salsa', 'made_from_recipe_id' => $salsa->id]);

    MitchenServer::actingAs($this->cook)
        ->tool(UpdateIngredient::class, ['ingredient' => 'Hot salsa', ...$arguments($salsa)])
        ->assertHasErrors([$error]);

    expect($hot->fresh())
        ->sourcing->toBe(Sourcing::Grocery)
        ->made_from_recipe_id->toBeNull();
})->with([
    'a batch for something bought' => [fn () => ['batch' => '1 pint'], 'Hot salsa isn\'t homemade'],
    'a recipe that isn\'t there' => [fn () => ['recipe_id' => 999], 'Recipe 999 was not found.'],
    'a variant the recipe hasn\'t got' => [fn (Recipe $salsa) => ['recipe_id' => $salsa->id, 'variant' => 'Smoky'], 'Fresh salsa has these variants: Hot.'],
    'a recipe that\'s another ingredient\'s' => [fn (Recipe $salsa) => ['recipe_id' => $salsa->id], 'Fresh salsa already makes Salsa.'],
    'a variant with no recipe' => [fn () => ['homemade' => true, 'variant' => 'Hot'], 'Pass recipe_id with the variant.'],
    'a batch that isn\'t an amount' => [fn (Recipe $salsa) => ['recipe_id' => $salsa->id, 'variant' => 'Hot', 'batch' => 'about half'], 'That doesn\'t say how much a batch makes.'],
    'a batch it can\'t read' => [fn (Recipe $salsa) => ['recipe_id' => $salsa->id, 'variant' => 'Hot', 'batch' => '2 sleeves'], 'Nothing was saved.'],
]);

it('says to make a homemade staple on the restock list, and leaves it off the shopping list', function () {
    $onions = homemadeStaple();
    Ingredient::factory()->core()->create(['name' => 'Rice', 'stock_target' => '5 lb']);

    MitchenServer::actingAs($this->cook)
        ->tool(RestockList::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('ingredients.0.name', 'Pickled red onions')
            ->where('ingredients.0.homemade', true)
            ->where('ingredients.0.to_buy', null)
            ->where('ingredients.0.to_make', '1 pint')
            ->where('ingredients.0.made_from', [
                'recipe_id' => $onions->made_from_recipe_id,
                'recipe' => 'Pickled red onions',
                'variant' => null,
                'readiness' => 'quick_shop',
                'missing' => 'Red onion',
            ])
            ->where('ingredients.1.name', 'Rice')
            ->where('ingredients.1.to_buy', '5 lb')
            ->where('ingredients.1.to_make', null)
            ->where('ingredients.1.made_from', null)
            ->etc());

    MitchenServer::actingAs($this->cook)
        ->tool(AddToShoppingList::class, ['restock_list' => true])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('on_the_list', 1)
            ->where('on_the_list.0.name', 'Rice')
            ->etc());

    expect(ShoppingListItem::query()->pluck('name')->all())->toBe(['Rice']);
});

it('puts the batch away when a cook of the recipe says how much it made', function () {
    $onions = homemadeStaple();

    MitchenServer::actingAs($this->cook)
        ->tool(LogCook::class, ['recipe_id' => $onions->made_from_recipe_id, 'thoughts' => 'Good.', 'made' => 'a pint'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('makes', ['ingredient' => 'Pickled red onions', 'batch' => '1 pint'])
            ->where('put_away.quantity', '1 pint')
            ->where('put_away.location', 'pantry')
            ->where('put_away.ripening_until', '2026-12-10')
            ->etc());

    expect($onions->inventoryItems()->sole())
        ->location->toBe(StorageLocation::Pantry)
        ->ready_on->toDateString()->toBe('2026-12-10');
});

it('puts a batch where and ready when it\'s told, as the ingredient the variant makes', function () {
    [$salsa, $hot] = salsaAndHotSalsa();
    $hot->update(['sourcing' => Sourcing::Homemade, 'made_from_recipe_id' => $salsa->id, 'made_from_variant' => 'Hot']);

    MitchenServer::actingAs($this->cook)
        ->tool(LogCook::class, ['recipe_id' => $salsa->id, 'variant' => 'hot', 'made' => '2 cups', 'location' => 'fridge', 'ready_on' => '2026-12-08'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('makes.ingredient', 'Hot salsa')
            ->where('put_away.quantity', '2 cups')
            ->where('put_away.location', 'fridge')
            ->where('put_away.ripening_until', '2026-12-08')
            ->etc());

    expect(InventoryItem::query()->sole()->ingredient_id)->toBe($hot->id);
});

it('logs nothing when there\'s no batch to put away, or it can\'t read how much', function (Closure $recipe, string $made, string $error) {
    $onions = homemadeStaple();

    MitchenServer::actingAs($this->cook)
        ->tool(LogCook::class, ['recipe_id' => $recipe($onions)->id, 'made' => $made])
        ->assertHasErrors([$error]);

    expect(CookLog::query()->count())->toBe(0)
        ->and(InventoryItem::query()->count())->toBe(0);
})->with([
    'a recipe that makes no ingredient' => [fn () => Recipe::factory()->create(['name' => 'Tacos']), '1 pint', 'Tacos isn\'t the recipe a homemade ingredient is made from'],
    'an amount it can\'t read' => [fn (Ingredient $onions) => $onions->madeFrom, '2 sleeves', 'Nothing was saved.'],
]);

it('says what a recipe makes, and which recipe a homemade ingredient in it is made from', function () {
    $onions = homemadeStaple();
    $onions->inventoryItems()->create(['location' => StorageLocation::Fridge, 'quantity' => 'low']);
    $tacos = Recipe::factory()->create(['name' => 'Tacos']);
    $tacos->ingredients()->create(['name' => 'Pickled red onions', 'sort' => 0]);
    $tacos->ingredients()->create(['name' => 'Limes', 'sort' => 1]);

    MitchenServer::actingAs($this->cook)
        ->tool(GetRecipe::class, ['recipe_id' => $onions->made_from_recipe_id, 'scale' => 2])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('makes.ingredient', 'Pickled red onions')
            ->where('makes.batch', '2 pints')
            ->where('makes.needs_restock', true)
            ->where('makes.on_hand.0.quantity', 'Low')
            ->etc());

    MitchenServer::actingAs($this->cook)
        ->tool(GetRecipe::class, ['recipe_id' => $tacos->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('makes', null)
            ->where('ingredients.0.homemade', true)
            ->where('ingredients.0.made_from', ['recipe_id' => $onions->made_from_recipe_id, 'recipe' => 'Pickled red onions', 'variant' => null])
            ->where('ingredients.1.homemade', false)
            ->where('ingredients.1.made_from', null)
            ->etc());
});

it('names the recipe to make a batch from in a planned meal\'s make task', function () {
    $onions = homemadeStaple();
    $tacos = Recipe::factory()->create(['name' => 'Tacos']);
    $tacos->ingredients()->create(['name' => 'Pickled red onions']);
    MealPlanEntry::factory()->for($tacos)->on('2026-12-12')->create();

    MitchenServer::actingAs($this->cook)
        ->tool(GetMealPlan::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('prep', 1)
            ->where('prep.0.kind', 'make')
            ->where('prep.0.on', '2026-12-09')
            ->where('prep.0.task', 'Make Pickled red onions')
            ->where('prep.0.detail', 'Takes about 3 days, needs Red onion')
            ->where('prep.0.recipe_id', $onions->made_from_recipe_id)
            ->where('prep.0.variant', null)
            ->etc());
});
