<?php

use App\Enums\IngredientCategory;
use App\Enums\Meal;
use App\Enums\Sourcing;
use App\Enums\StorageLocation;
use App\Filament\Pages\MealPlan;
use App\Filament\Resources\Ingredients\Pages\ManageIngredients;
use App\Filament\Resources\Recipes\Pages\ViewRecipe;
use App\Filament\Resources\Recipes\RecipeResource;
use App\Filament\Resources\ShoppingListItems\Pages\ManageShoppingListItems;
use App\Filament\Widgets\RestockList;
use App\Models\CookLog;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\ShoppingListItem;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;

use function Pest\Livewire\livewire;

beforeEach(function () {
    // A Monday.
    $this->travelTo('2026-12-07 09:00');

    actingAsCook();
});

/**
 * Fresh salsa with a Hot variant. As written it makes Salsa (a pint), as Hot it makes Hot
 * salsa (a cup): two ingredients from one recipe.
 *
 * @return array{Recipe, Ingredient, Ingredient}
 */
function salsaTwoWays(): array
{
    $recipe = Recipe::factory()->create(['name' => 'Fresh salsa']);
    $recipe->variants()->create(['name' => 'Hot']);

    $salsa = Ingredient::factory()->core()->homemade()->create(['name' => 'Salsa', 'category' => IngredientCategory::Produce, 'made_from_recipe_id' => $recipe->id, 'batch' => '1 pint']);
    $hot = Ingredient::factory()->core()->homemade()->create(['name' => 'Hot salsa', 'category' => IngredientCategory::Produce, 'made_from_recipe_id' => $recipe->id, 'made_from_variant' => 'Hot', 'batch' => '1 cup']);

    return [$recipe, $salsa, $hot];
}

/**
 * Tacos that call for one ingredient, planned for dinner on a day.
 */
function tacosNeeding(string $ingredient, string $on): MealPlanEntry
{
    $tacos = Recipe::factory()->create(['name' => 'Tacos']);
    $tacos->ingredients()->create(['name' => $ingredient, 'quantity' => '½ cup']);

    return MealPlanEntry::factory()->for($tacos)->on($on)->create();
}

it('makes an ingredient homemade from a recipe\'s variant, with what a batch makes and how long it sits', function () {
    $salsa = Recipe::factory()->create(['name' => 'Fresh salsa']);
    $salsa->variants()->create(['name' => 'Hot']);
    $hot = Ingredient::factory()->create(['name' => 'Hot salsa']);

    livewire(ManageIngredients::class)
        ->callAction(TestAction::make('edit')->table($hot), data: [
            'sourcing' => Sourcing::Homemade,
            'made_from_recipe_id' => $salsa->id,
            'made_from_variant' => 'Hot',
            'batch' => 'a pint',
            'lead_days' => 2,
        ])
        ->assertHasNoFormErrors()
        ->assertTableColumnStateSet('sourcing', 'Homemade, about 2 days', $hot)
        ->assertTableColumnHasDescription('sourcing', 'From Fresh salsa (Hot)', $hot);

    expect($hot->fresh())
        ->sourcing->toBe(Sourcing::Homemade)
        ->made_from_recipe_id->toBe($salsa->id)
        ->made_from_variant->toBe('Hot')
        ->lead_days->toBe(2)
        ->and($hot->fresh()->batch->format())->toBe('1 pint');
});

it('rejects a recipe that\'s another ingredient\'s already, and a batch that isn\'t an amount', function () {
    $onions = homemadeStaple();
    $other = Ingredient::factory()->create(['name' => 'Quick pickles']);

    livewire(ManageIngredients::class)
        ->callAction(TestAction::make('edit')->table($other), data: [
            'sourcing' => Sourcing::Homemade,
            'made_from_recipe_id' => $onions->made_from_recipe_id,
            'batch' => 'about half',
        ])
        ->assertHasFormErrors([
            'made_from_recipe_id' => 'Pickled red onions already makes Pickled red onions.',
            'batch' => 'That doesn\'t say how much a batch makes. Try an amount such as "1 pint", "2 jars" or "a dozen".',
        ]);

    expect($other->fresh()->sourcing)->toBe(Sourcing::Grocery);
});

it('says to make a homemade staple, with whether the kitchen has what its recipe takes, and never puts it on the shopping list', function () {
    $onions = homemadeStaple();
    $rice = Ingredient::factory()->core()->create(['name' => 'Rice']);

    livewire(RestockList::class)
        ->assertTableColumnHasDescription('name', 'Make a batch (1 pint) · Needs Red onion', $onions)
        ->assertActionHidden(TestAction::make('addToShoppingList')->table($onions))
        ->assertActionVisible(TestAction::make('recipe')->table($onions))
        ->assertActionHidden(TestAction::make('recipe')->table($rice))
        ->assertActionHidden(TestAction::make('planBatch')->table($rice))
        ->callAction(TestAction::make('addAllToShoppingList')->table())
        ->assertNotified('Added Rice to the shopping list')
        ->assertActionHidden(TestAction::make('addAllToShoppingList')->table());

    InventoryItem::factory()->for(Ingredient::query()->named('Red onion')->sole())->create(['quantity' => '3']);

    livewire(RestockList::class)
        ->assertTableColumnHasDescription('name', 'Make a batch (1 pint) · You have what it takes', $onions);

    expect(ShoppingListItem::query()->pluck('name')->all())->toBe(['Rice']);
});

it('doesn\'t count what the cook makes among what the shopping list can take from the restock list', function () {
    homemadeStaple();

    livewire(ManageShoppingListItems::class)->assertActionHidden('addRestockList');
});

it('plans a batch from the restock list, as the variant that makes the ingredient', function () {
    [$recipe, , $hot] = salsaTwoWays();

    livewire(RestockList::class)
        ->mountAction(TestAction::make('planBatch')->table($hot))
        ->assertSchemaStateSet(['planned_on' => '2026-12-07'])
        ->setActionData(['planned_on' => '2026-12-09'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Planned Fresh salsa for Wed');

    expect(MealPlanEntry::query()->sole())
        ->recipe_id->toBe($recipe->id)
        ->variant->toBe('Hot')
        ->meal->toBe(Meal::Other)
        ->planned_on->toDateString()->toBe('2026-12-09');
});

it('restocks a homemade staple with what a batch makes, not ready until it has sat', function () {
    $onions = homemadeStaple();

    livewire(RestockList::class)
        ->mountAction(TestAction::make('restock')->table($onions))
        ->assertSchemaStateSet(['quantity' => '1 pint', 'ready_on' => '2026-12-10'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($onions->inventoryItems()->sole())
        ->ready_on->toDateString()->toBe('2026-12-10')
        ->quantity->format()->toBe('1 pint');
});

it('puts the batch away when the recipe a homemade ingredient is made from is made', function () {
    $onions = homemadeStaple();
    $onions->inventoryItems()->create(['location' => StorageLocation::Fridge, 'quantity' => 'low']);

    livewire(ViewRecipe::class, ['record' => $onions->madeFrom->getRouteKey()])
        ->set('scale', 2)
        ->mountAction('madeIt')
        ->assertSchemaStateSet(['batch_quantity' => '2 pints', 'batch_location' => StorageLocation::Fridge, 'batch_ready_on' => '2026-12-10'])
        ->setActionData(['thoughts' => 'Good.'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified(Notification::make()->title('Added to the cook log')->body('Put away Pickled red onions: 2 pints · Fridge, ready Thu, Dec 10')->success());

    expect($onions->inventoryItems()->sole())
        ->location->toBe(StorageLocation::Fridge)
        ->ready_on->toDateString()->toBe('2026-12-10')
        ->quantity->format()->toBe('2 pints')
        ->and(CookLog::query()->sole()->thoughts)->toBe('Good.');
});

it('only logs the cook when how much it made is left blank', function () {
    $onions = homemadeStaple();

    livewire(ViewRecipe::class, ['record' => $onions->madeFrom->getRouteKey()])
        ->callAction('madeIt', data: ['batch_quantity' => ''])
        ->assertHasNoFormErrors()
        ->assertNotified(Notification::make()->title('Added to the cook log')->success());

    expect($onions->inventoryItems()->count())->toBe(0)
        ->and(CookLog::query()->count())->toBe(1);
});

it('puts away the ingredient the variant makes', function () {
    [$recipe, , $hot] = salsaTwoWays();

    livewire(ViewRecipe::class, ['record' => $recipe->getRouteKey()])
        ->mountAction('madeIt')
        ->assertSchemaStateSet(['batch_quantity' => '1 pint', 'batch_ready_on' => null])
        ->setActionData(['variant' => 'Hot'])
        ->assertSchemaStateSet(['batch_quantity' => '1 cup'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(InventoryItem::query()->sole())
        ->ingredient_id->toBe($hot->id)
        ->location->toBe(StorageLocation::Fridge)
        ->quantity->format()->toBe('1 cup')
        ->and(CookLog::query()->sole()->variant)->toBe('Hot');
});

it('says what a recipe restocks, and points a homemade ingredient that\'s out to its recipe', function () {
    $onions = homemadeStaple();
    $tacos = tacosNeeding('Pickled red onions', '2026-12-09')->recipe;

    $this->get(RecipeResource::getUrl('view', ['record' => $onions->madeFrom]))
        ->assertOk()
        ->assertSeeInOrder(['Restocks your', 'Pickled red onions', 'None on hand']);

    $this->get(RecipeResource::getUrl('view', ['record' => $tacos]))
        ->assertOk()
        ->assertDontSee('Restocks your')
        ->assertSeeInOrder(['homemade, about 3 days', 'Make it:', RecipeResource::getUrl('view', ['record' => $onions->madeFrom])]);
});

it('offers to plan a batch from a make task, which then takes the task\'s place', function () {
    [$recipe, , $hot] = salsaTwoWays();
    tacosNeeding('Hot salsa', '2026-12-10');

    $this->get(MealPlan::getUrl())
        ->assertOk()
        ->assertSeeInOrder(['Make Hot salsa', 'For Tacos, Thu dinner', 'Plan a batch']);

    livewire(MealPlan::class)
        ->mountAction(TestAction::make('plan')->arguments(['date' => '2026-12-10', 'meal' => 'other', 'makes' => $hot->id]))
        ->assertSchemaStateSet(['planned_on' => '2026-12-10', 'meal' => Meal::Other, 'recipe_id' => $recipe->id, 'variant' => 'Hot'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertDontSee('Make Hot salsa');

    expect(MealPlanEntry::query()->where('recipe_id', $recipe->id)->sole())
        ->variant->toBe('Hot')
        ->meal->toBe(Meal::Other);
});

it('puts the batch away when a planned batch is made', function () {
    $onions = homemadeStaple();
    $batch = MealPlanEntry::factory()->for($onions->madeFrom)->on('2026-12-07', Meal::Other)->create(['scale' => 2]);

    livewire(MealPlan::class)
        ->mountAction(TestAction::make('madeIt')->arguments(['entry' => $batch->id]))
        ->assertSchemaStateSet(['batch_quantity' => '2 pints', 'batch_ready_on' => '2026-12-10'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertDispatched('inventory-updated');

    expect($onions->inventoryItems()->sole()->quantity->format())->toBe('2 pints')
        ->and($batch->fresh()->isMade())->toBeTrue();
});
