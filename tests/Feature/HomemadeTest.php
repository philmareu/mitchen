<?php

use App\Actions\AddToShoppingList;
use App\Actions\PlanMeal;
use App\Actions\PutAwayBatch;
use App\Enums\IngredientCategory;
use App\Enums\Meal;
use App\Enums\PrepKind;
use App\Enums\Sourcing;
use App\Enums\StorageLocation;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\ShoppingListItem;
use App\Support\PrepPlan;
use App\Support\PrepTask;
use App\Support\Quantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

// A Monday, so the days of the week in the tests are known.
beforeEach(fn () => $this->travelTo('2026-12-07 09:00'));

/**
 * Tacos that call for these ingredients, planned for dinner on a day.
 *
 * @param  list<string>  $ingredients
 */
function tacosWith(array $ingredients, string $on): MealPlanEntry
{
    $tacos = Recipe::factory()->create(['name' => 'Tacos']);

    foreach ($ingredients as $sort => $ingredient) {
        $tacos->ingredients()->create(['name' => $ingredient, 'quantity' => '½ cup', 'sort' => $sort]);
    }

    return MealPlanEntry::factory()->for($tacos)->on($on)->create();
}

/**
 * What a planned meal needs done ahead, as the kitchen and the plan are now.
 *
 * @return Collection<int, PrepTask>
 */
function aheadOf(MealPlanEntry $entry): Collection
{
    return PrepPlan::forEntry(MealPlanEntry::query()->withKitchen()->findOrFail($entry->id));
}

/**
 * Fresh salsa with a Hot variant, and Hot salsa: the ingredient that variant makes.
 */
function hotSalsa(): Ingredient
{
    $salsa = Recipe::factory()->create(['name' => 'Fresh salsa']);
    $salsa->variants()->create(['name' => 'Hot']);

    return Ingredient::factory()->homemade()->create(['name' => 'Hot salsa', 'made_from_recipe_id' => $salsa->id, 'made_from_variant' => 'Hot']);
}

it('leaves what the cook makes off the shopping list when the restock list is added', function () {
    homemadeStaple();
    Ingredient::factory()->core()->create(['name' => 'Rice']);

    expect(app(AddToShoppingList::class)->restockList())->toBe(['Rice'])
        ->and(ShoppingListItem::query()->pluck('name')->all())->toBe(['Rice']);
});

it('leaves a homemade ingredient out of what a recipe needs bought', function () {
    homemadeStaple();
    $tacos = tacosWith(['Pickled red onions', 'Limes'], '2026-12-09')->recipe;

    expect($tacos->load(Recipe::KITCHEN)->ingredientsToBuy()->pluck('name')->all())->toBe(['Limes']);
});

it('keeps a recipe, variant and batch only on a homemade ingredient, with the variant spelled as the recipe has it', function () {
    $hot = hotSalsa();
    $hot->update(['made_from_variant' => ' hot ', 'batch' => '1 pint']);

    expect($hot->fresh())
        ->made_from_variant->toBe('Hot')
        ->madeFromLabel()->toBe('Fresh salsa (Hot)')
        ->and($hot->fresh()->batch->format())->toBe('1 pint');

    $hot->update(['made_from_variant' => 'Smoky']);

    expect($hot->fresh())
        ->made_from_variant->toBeNull()
        ->madeFromLabel()->toBe('Fresh salsa');

    $hot->update(['sourcing' => Sourcing::Grocery]);

    expect($hot->fresh())
        ->made_from_recipe_id->toBeNull()
        ->madeFromLabel()->toBeNull()
        ->and($hot->fresh()->batch->isUnknown())->toBeTrue();
});

it('knows which homemade ingredient a recipe makes, as written and as a variant', function () {
    $hot = hotSalsa();
    $salsa = $hot->madeFrom;
    $mild = $salsa->variants()->create(['name' => 'No cilantro']);

    // Only the Hot variant is an ingredient so far.
    expect($salsa->makesAs())->toBeNull()
        ->and($salsa->makesAs($mild))->toBeNull()
        ->and($salsa->makesAs($salsa->variants->firstWhere('name', 'Hot'))?->id)->toBe($hot->id);

    $jar = Ingredient::factory()->homemade()->create(['name' => 'Salsa', 'made_from_recipe_id' => $salsa->id]);
    $salsa->refresh();

    // A variant that isn't an ingredient of its own is still the salsa.
    expect($salsa->makesAs()?->id)->toBe($jar->id)
        ->and($salsa->makesAs($mild)?->id)->toBe($jar->id)
        ->and($salsa->makesAs($salsa->variants->firstWhere('name', 'Hot'))?->id)->toBe($hot->id);
});

it('says what restocking takes: buying, or making for something homemade', function (array $ingredient, ?string $label) {
    expect(Ingredient::factory()->core()->create($ingredient)->restockLabel())->toBe($label);
})->with([
    'bought, up to a target' => [['stock_target' => '10 lb'], 'Buy 10 lb'],
    'bought, no target' => [[], null],
    'homemade, up to a target' => [['sourcing' => Sourcing::Homemade, 'stock_target' => '2 pints', 'batch' => '1 pint'], 'Make 2 pints'],
    'homemade, a batch' => [['sourcing' => Sourcing::Homemade, 'batch' => '1 pint'], 'Make a batch (1 pint)'],
    'homemade, no amount' => [['sourcing' => Sourcing::Homemade], 'Make a batch'],
]);

it('puts a batch away where the ingredient is kept, not ready until it has sat, and takes it off the shopping list', function () {
    $onions = homemadeStaple();
    $jar = InventoryItem::factory()->for($onions)->create(['location' => StorageLocation::Fridge, 'quantity' => 'low']);
    ShoppingListItem::factory()->create(['name' => 'Pickled red onions']);

    $item = app(PutAwayBatch::class)->handle($onions, Quantity::parse('1 pint'), readyOn: $onions->readyWhenMade());

    expect($item->id)->toBe($jar->id)
        ->and($item->fresh())
        ->location->toBe(StorageLocation::Fridge)
        ->ready_on->toDateString()->toBe('2026-12-10')
        ->and($item->fresh()->quantity->format())->toBe('1 pint')
        ->and(ShoppingListItem::query()->count())->toBe(0)
        ->and(PutAwayBatch::describe($onions, $item))->toBe('Put away Pickled red onions: 1 pint · Fridge, ready Thu, Dec 10');
});

it('puts a batch of something new where its aisle goes, ready now when it doesn\'t have to sit', function () {
    $tortillas = Ingredient::factory()->homemade()->create(['name' => 'Corn tortillas', 'category' => IngredientCategory::Bakery]);

    $item = app(PutAwayBatch::class)->handle($tortillas, Quantity::parse('12'), readyOn: $tortillas->readyWhenMade());

    expect($item->fresh())
        ->location->toBe(StorageLocation::Counter)
        ->ready_on->toBeNull()
        ->and(PutAwayBatch::describe($tortillas, $item))->toBe('Put away Corn tortillas: 12 · Counter');
});

it('says to make what\'s homemade on the day, or earlier when it has to sit, with what its recipe needs', function () {
    homemadeStaple('Salsa', ['lead_days' => null]);
    homemadeStaple();
    InventoryItem::factory()->for(Ingredient::query()->named('Red onion')->sole())->create(['quantity' => '3']);
    Recipe::query()->where('name', 'Salsa')->sole()->ingredients()->create(['name' => 'Jalapeños', 'sort' => 1]);

    $entry = tacosWith(['Salsa', 'Pickled red onions'], '2026-12-12');

    expect(aheadOf($entry)->map(fn (PrepTask $task): array => [$task->kind, $task->task, $task->detail, $task->on()->toDateString()])->all())->toBe([
        [PrepKind::Make, 'Make Salsa', 'Needs Jalapeños', '2026-12-12'],
        [PrepKind::Make, 'Make Pickled red onions', 'Takes about 3 days', '2026-12-09'],
    ]);
});

it('leaves the making to a batch that\'s on the plan in time, and says when one is planned too late', function () {
    $onions = homemadeStaple();
    $entry = tacosWith(['Pickled red onions'], '2026-12-12');

    $batch = app(PlanMeal::class)->handle(CarbonImmutable::parse('2026-12-09'), Meal::Other, $onions->madeFrom);

    expect(aheadOf($entry))->toBeEmpty();

    $batch->update(['planned_on' => '2026-12-11']);
    $late = aheadOf($entry)->sole();

    expect($late)
        ->kind->toBe(PrepKind::Make)
        ->problem->toBe('The batch planned for Fri, Dec 11 won\'t be ready until Mon, Dec 14')
        ->and($late->on()->toDateString())->toBe('2026-12-09');
});

it('only counts a batch made the way that makes the ingredient', function () {
    $hot = hotSalsa();
    $entry = tacosWith(['Hot salsa'], '2026-12-10');

    $batch = app(PlanMeal::class)->handle(CarbonImmutable::parse('2026-12-09'), Meal::Other, $hot->madeFrom);

    expect(aheadOf($entry)->sole()->task)->toBe('Make Hot salsa');

    app(PlanMeal::class)->change($batch, ['variant' => 'Hot']);

    expect(aheadOf($entry))->toBeEmpty();
});
