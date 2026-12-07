<?php

use App\Actions\AddToShoppingList;
use App\Actions\FinishPrepTask;
use App\Actions\PlanMeal;
use App\Enums\IngredientCategory;
use App\Enums\Meal;
use App\Enums\PrepKind;
use App\Enums\StorageLocation;
use App\Models\CookLog;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\ShoppingListItem;
use App\Support\PrepPlan;
use App\Support\PrepTask;
use Illuminate\Support\Collection;

// A Monday, so the days of the week in the tests are known.
beforeEach(fn () => $this->travelTo('2026-12-07 09:00'));

/**
 * A recipe with these ingredient lines (name => quantity), planned for dinner on a day.
 *
 * @param  array<string, string|null>  $ingredients
 * @param  array<string, mixed>  $recipe
 */
function plannedDinner(string $name, array $ingredients, string $on, array $recipe = []): MealPlanEntry
{
    $made = Recipe::factory()->create(['name' => $name, ...$recipe]);

    foreach (array_keys($ingredients) as $sort => $ingredient) {
        $made->ingredients()->create(['name' => $ingredient, 'quantity' => $ingredients[$ingredient], 'sort' => $sort]);
    }

    return MealPlanEntry::factory()->for($made)->on($on)->create();
}

/**
 * Some of an ingredient in one place.
 *
 * @param  array<string, mixed>  $ingredient
 * @param  array<string, mixed>  $item
 */
function kept(string $name, StorageLocation $where, array $ingredient = [], array $item = []): InventoryItem
{
    $catalog = Ingredient::query()->named($name)->first() ?? Ingredient::factory()->create(['name' => $name, 'category' => IngredientCategory::Other]);
    $catalog->update($ingredient);

    return InventoryItem::factory()->for($catalog)->create(['location' => $where, 'quantity' => '2 lb', ...$item]);
}

/**
 * What an entry needs done ahead, as the kitchen is now.
 *
 * @return Collection<int, PrepTask>
 */
function prepFor(MealPlanEntry $entry): Collection
{
    return PrepPlan::forEntry(MealPlanEntry::query()->withKitchen()->findOrFail($entry->id));
}

it('adds a recipe or just words to a meal, after what it already has', function () {
    $tacos = Recipe::factory()->create(['name' => 'Tacos']);

    $first = app(PlanMeal::class)->handle(today(), Meal::Dinner, $tacos, scale: 2, note: ' Taco night ');
    $second = app(PlanMeal::class)->handle(today(), Meal::Dinner, ' Leftover rice ');

    expect($first->fresh())
        ->title()->toBe('Tacos')
        ->scale->toBe(2.0)
        ->note->toBe('Taco night')
        ->and($second->fresh())
        ->recipe_id->toBeNull()
        ->title()->toBe('Leftover rice')
        ->sort->toBeGreaterThan($first->sort)
        ->and(MealPlanEntry::query()->inSlot(today(), Meal::Dinner)->inOrder()->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and(MealPlanEntry::query()->inSlot(today(), Meal::Lunch)->count())->toBe(0);
});

it('plans a variant in the recipe\'s spelling and drops one the recipe hasn\'t got', function () {
    $salsa = Recipe::factory()->create();
    $salsa->variants()->create(['name' => 'Hot']);

    $hot = app(PlanMeal::class)->handle(today(), Meal::Other, $salsa, 'hot');
    $unknown = app(PlanMeal::class)->handle(today(), Meal::Other, $salsa, 'Smoky');

    expect($hot->variant)->toBe('Hot')
        ->and($hot->recipeVariant()?->name)->toBe('Hot')
        ->and($unknown->variant)->toBeNull();
});

it('moves an entry to the end of another meal and forgets what was done when the recipe changes', function () {
    $entry = plannedDinner('Brined chicken', [], '2026-12-09', ['prep_ahead' => [['task' => 'Brine the chicken', 'days_before' => 1]]]);
    $entry->markPrepDone('Brine the chicken');
    $lunch = MealPlanEntry::factory()->words('Sandwiches')->on('2026-12-10', Meal::Lunch)->create(['sort' => 4]);

    $moved = app(PlanMeal::class)->change($entry, ['planned_on' => today()->addDays(3), 'meal' => Meal::Lunch]);

    expect($moved->fresh())
        ->planned_on->toDateString()->toBe('2026-12-10')
        ->meal->toBe(Meal::Lunch)
        ->sort->toBe($lunch->sort + 1)
        ->prep_done->toBe(['Brine the chicken']);

    app(PlanMeal::class)->change($moved, ['recipe_id' => Recipe::factory()->create()->id]);

    expect($moved->fresh()->prep_done)->toBeNull();
});

it('marks a planned recipe as made when it\'s logged for that day', function () {
    $tonight = plannedDinner('Curry', [], '2026-12-07');
    $thursday = MealPlanEntry::factory()->for($tonight->recipe)->on('2026-12-10')->create();

    $log = $tonight->recipe->cookLogs()->create(['cooked_on' => '2026-12-07']);

    expect($tonight->fresh())
        ->isMade()->toBeTrue()
        ->cook_log_id->toBe($log->id)
        ->and($thursday->fresh()->isMade())->toBeFalse();
});

it('takes meat that\'s only in the freezer out the day before', function () {
    $entry = plannedDinner('Curry', ['Chicken thighs' => '2 lb'], '2026-12-10');
    kept('Chicken thighs', StorageLocation::Freezer, ['category' => IngredientCategory::MeatAndSeafood]);

    $task = prepFor($entry)->sole();

    expect($task)
        ->kind->toBe(PrepKind::Thaw)
        ->task->toBe('Take Chicken thighs out of the freezer')
        ->detail->toBe('2 lb in the freezer')
        ->for()->toBe('Curry, Thu dinner')
        ->isOverdue()->toBeFalse()
        ->and($task->on()->toDateString())->toBe('2026-12-09');
});

it('thaws as far ahead as the ingredient says, and not at all at zero', function (?int $thawDays, IngredientCategory $category, ?string $on) {
    $entry = plannedDinner('Roast', ['Turkey' => '1'], '2026-12-12');
    kept('Turkey', StorageLocation::Freezer, ['category' => $category, 'thaw_days' => $thawDays]);

    expect(prepFor($entry)->first()?->on()->toDateString())->toBe($on);
})->with([
    'three days for a turkey' => [3, IngredientCategory::MeatAndSeafood, '2026-12-09'],
    'cooked from frozen' => [0, IngredientCategory::MeatAndSeafood, null],
    'nothing set for another aisle' => [null, IngredientCategory::Frozen, null],
    'a day set for another aisle' => [1, IngredientCategory::DairyAndEggs, '2026-12-11'],
]);

it('leaves the freezer alone when some is in the fridge', function () {
    $entry = plannedDinner('Curry', ['Chicken thighs' => '2 lb'], '2026-12-10');
    kept('Chicken thighs', StorageLocation::Freezer, ['category' => IngredientCategory::MeatAndSeafood]);
    kept('Chicken thighs', StorageLocation::Fridge);

    expect(prepFor($entry))->toBeEmpty();
});

it('waits on what\'s ripening and says when it won\'t be ready in time', function () {
    kept('Avocados', StorageLocation::Counter, item: ['ready_on' => '2026-12-10']);
    $inTime = plannedDinner('Tacos', ['Avocados' => '2'], '2026-12-11');
    $tooSoon = plannedDinner('Toast', ['Avocados' => '1'], '2026-12-08');

    $waiting = prepFor($inTime)->sole();
    $late = prepFor($tooSoon)->sole();

    expect($waiting)
        ->kind->toBe(PrepKind::Ripen)
        ->task->toBe('Avocados should be ready')
        ->problem->toBeNull()
        ->isTooLate()->toBeFalse()
        ->and($waiting->on()->toDateString())->toBe('2026-12-10')
        ->and($late)
        ->problem->toBe('Not ready until Thu, Dec 10')
        ->isTooLate()->toBeTrue()
        ->and($late->on()->toDateString())->toBe('2026-12-08');
});

it('says when to make, get or buy what\'s out and takes days', function () {
    Ingredient::factory()->makeAhead(3)->create(['name' => 'Pickled red onions']);
    Ingredient::factory()->hardToFind(7)->create(['name' => 'Guajillo chiles']);
    Ingredient::factory()->create(['name' => 'Avocados', 'ripen_days' => 3]);
    Ingredient::factory()->create(['name' => 'Limes']);
    ShoppingListItem::factory()->create(['name' => 'Avocados']);

    $entry = plannedDinner('Tacos', ['Pickled red onions' => '½ cup', 'Guajillo chiles' => '4', 'Avocados' => '2', 'Limes' => '2'], '2026-12-20');

    expect(prepFor($entry)->map(fn (PrepTask $task): array => [$task->kind, $task->task, $task->detail, $task->on()->toDateString()])->all())->toBe([
        [PrepKind::Make, 'Make Pickled red onions', 'Takes about 3 days', '2026-12-17'],
        [PrepKind::Buy, 'Get Guajillo chiles', 'Hard to find, about a week', '2026-12-13'],
        [PrepKind::Buy, 'Buy Avocados', 'Takes about 3 days to ripen, on the shopping list', '2026-12-17'],
    ]);
});

it('flags a seasonal ingredient that\'s out of season on the day', function () {
    Ingredient::factory()->seasonal([6, 7, 8])->create(['name' => 'Fresh corn']);
    $entry = plannedDinner('Corn salad', ['Fresh corn' => '4 ears'], '2026-12-12');

    expect(prepFor($entry)->sole())
        ->kind->toBe(PrepKind::Buy)
        ->task->toBe('Find Fresh corn')
        ->problem->toBe('Out of season (in season Jun–Aug)')
        ->isTooLate()->toBeTrue();
});

it('turns what the recipe does ahead into tasks, earliest first, and remembers the ones done', function () {
    $entry = plannedDinner('Stew', [], '2026-12-10', ['prep_ahead' => [
        ['task' => 'Start the slow cooker', 'days_before' => '0'],
        ['task' => 'Brine the beef', 'days_before' => 2],
    ]]);

    $entry->markPrepDone('brine the beef');

    expect(prepFor($entry)->map(fn (PrepTask $task): array => [$task->kind, $task->task, $task->on()->toDateString(), $task->isDone])->all())->toBe([
        [PrepKind::DoAhead, 'Brine the beef', '2026-12-08', true],
        [PrepKind::DoAhead, 'Start the slow cooker', '2026-12-10', false],
    ]);
});

it('shows a task that should have been done already today, as overdue', function () {
    $entry = plannedDinner('Roast', ['Turkey' => '1'], '2026-12-08');
    kept('Turkey', StorageLocation::Freezer, ['thaw_days' => 3]);

    $task = prepFor($entry)->sole();

    expect($task->isOverdue())->toBeTrue()
        ->and($task->due->toDateString())->toBe('2026-12-05')
        ->and($task->on()->toDateString())->toBe('2026-12-07');
});

it('has no prep for words, a meal already made, a day gone by, or what a substitute covers', function () {
    kept('Chicken thighs', StorageLocation::Freezer, ['category' => IngredientCategory::MeatAndSeafood]);
    Ingredient::factory()->makeAhead(2)->create(['name' => 'Buttermilk']);
    kept('Milk', StorageLocation::Fridge);

    $words = MealPlanEntry::factory()->words()->on('2026-12-09')->create();
    $made = plannedDinner('Curry', ['Chicken thighs' => '2 lb'], '2026-12-09');
    $made->markMade(CookLog::factory()->for($made->recipe)->create(['cooked_on' => '2026-12-06']));
    $past = MealPlanEntry::factory()->for($made->recipe)->on('2026-12-06')->create();
    $covered = plannedDinner('Pancakes', ['Buttermilk' => '2 cups'], '2026-12-09');
    $covered->recipe->substitutes()->create(['instead_of' => 'Buttermilk'])->ingredients()->create(['name' => 'Milk']);

    expect(prepFor($words))->toBeEmpty()
        ->and(prepFor($made))->toBeEmpty()
        ->and(prepFor($past))->toBeEmpty()
        ->and(prepFor($covered))->toBeEmpty();
});

it('lists the tasks to do between two days, also for meals planned after them', function () {
    kept('Turkey', StorageLocation::Freezer, ['thaw_days' => 3]);
    kept('Chicken thighs', StorageLocation::Freezer, ['thaw_days' => 1]);
    plannedDinner('Roast', ['Turkey' => '1'], '2026-12-16');
    plannedDinner('Curry', ['Chicken thighs' => '2 lb'], '2026-12-09');
    plannedDinner('Soup', ['Chicken thighs' => '1 lb'], '2026-12-20');

    expect(PrepPlan::between(today(), today()->addDays(6))->map(fn (PrepTask $task): string => $task->on()->toDateString().' '.$task->for())->all())->toBe([
        '2026-12-08 Curry, Wed dinner',
        '2026-12-13 Roast, dinner on Wed, Dec 16',
    ]);
});

it('moves the pack to use first to the fridge when thawing is ticked off', function () {
    $entry = plannedDinner('Curry', ['Chicken thighs' => '2 lb'], '2026-12-08');
    $later = kept('Chicken thighs', StorageLocation::Freezer, ['category' => IngredientCategory::MeatAndSeafood], ['expires_on' => '2027-03-01']);
    $sooner = kept('Chicken thighs', StorageLocation::Freezer, item: ['quantity' => '1 lb', 'expires_on' => '2027-01-15']);

    $message = app(FinishPrepTask::class)->handle(prepFor($entry)->sole());

    expect($message)->toBe('Moved Chicken thighs (1 lb) to the fridge')
        ->and($sooner->fresh()->location)->toBe(StorageLocation::Fridge)
        ->and($later->fresh()->location)->toBe(StorageLocation::Freezer)
        ->and(prepFor($entry))->toBeEmpty();
});

it('makes what was ripening ready when that is ticked off', function () {
    $avocados = kept('Avocados', StorageLocation::Counter, item: ['ready_on' => '2026-12-09']);
    $entry = plannedDinner('Tacos', ['Avocados' => '2'], '2026-12-09');

    app(FinishPrepTask::class)->handle(prepFor($entry)->sole());

    expect($avocados->fresh()->isRipening())->toBeFalse()
        ->and(prepFor($entry))->toBeEmpty();
});

it('ticks one of the recipe\'s own tasks off and on again', function () {
    $entry = plannedDinner('Stew', [], '2026-12-10', ['prep_ahead' => [['task' => 'Brine the beef', 'days_before' => 1]]]);

    app(FinishPrepTask::class)->handle(prepFor($entry)->sole());

    expect(prepFor($entry)->sole()->isDone)->toBeTrue();

    app(FinishPrepTask::class)->undo(prepFor($entry)->sole());

    expect(prepFor($entry)->sole()->isDone)->toBeFalse();
});

it('finds a task again by its key, until the kitchen makes it go away', function () {
    $entry = plannedDinner('Curry', ['Chicken thighs' => '2 lb'], '2026-12-10');
    $pack = kept('Chicken thighs', StorageLocation::Freezer, ['category' => IngredientCategory::MeatAndSeafood]);
    $key = prepFor($entry)->sole()->key();

    expect(PrepPlan::find($key)?->task)->toBe('Take Chicken thighs out of the freezer');

    $pack->update(['location' => StorageLocation::Fridge]);

    expect(PrepPlan::find($key))->toBeNull()
        ->and(PrepPlan::find('nothing'))->toBeNull();
});

it('puts what the planned meals are missing on the shopping list once, adding the amounts up', function () {
    Ingredient::factory()->makeAhead(3)->create(['name' => 'Pickled red onions']);
    Ingredient::factory()->create(['name' => 'Cilantro']);
    ShoppingListItem::factory()->create(['name' => 'Cilantro']);
    kept('Tortillas', StorageLocation::Pantry);

    $tacos = plannedDinner('Tacos', ['Limes' => '2', 'Cilantro' => '1 bunch', 'Tortillas' => '8', 'Pickled red onions' => '½ cup', 'Salt' => 'to taste'], '2026-12-09');
    $tacos->update(['scale' => 2]);
    plannedDinner('Salsa', ['Limes' => '1', 'Salt' => 'a pinch'], '2026-12-10');
    plannedDinner('Old plan', ['Mangoes' => '2'], '2026-12-01');

    $entries = MealPlanEntry::query()->withKitchen()->inOrder()->get();
    $needs = app(AddToShoppingList::class)->planNeeds($entries);

    expect($needs->pluck('quantity', 'name')->all())->toBe(['Limes' => '5', 'Salt' => null])
        ->and($needs->firstWhere('name', 'Limes')['for'])->toBe(['Tacos (Wed dinner)', 'Salsa (Thu dinner)']);

    $added = app(AddToShoppingList::class)->fromPlan($entries);

    expect($added)->toBe(['Limes', 'Salt'])
        ->and(ShoppingListItem::query()->named('Limes')->sole()->quantity)->toBe('5')
        ->and(ShoppingListItem::query()->count())->toBe(3);
});

it('adds only the chosen needs of the plan to the shopping list', function () {
    $entry = plannedDinner('Tacos', ['Limes' => '2', 'Cilantro' => '1 bunch'], '2026-12-09');
    $entries = MealPlanEntry::query()->withKitchen()->get();
    $limes = (string) Ingredient::query()->named('Limes')->sole()->id;

    expect(app(AddToShoppingList::class)->fromPlan($entries, [$limes]))->toBe(['Limes'])
        ->and(ShoppingListItem::query()->pluck('name')->all())->toBe(['Limes']);
});

it('takes an entry off the plan with its recipe, and keeps it when the cook log entry goes', function () {
    $entry = plannedDinner('Curry', [], '2026-12-07');
    $log = $entry->recipe->cookLogs()->create(['cooked_on' => '2026-12-07']);

    $log->delete();

    expect($entry->fresh()->isMade())->toBeFalse();

    $entry->recipe->delete();

    expect(MealPlanEntry::query()->count())->toBe(0);
});
