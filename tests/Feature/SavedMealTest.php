<?php

use App\Actions\AddToShoppingList;
use App\Actions\LogMeal;
use App\Actions\PlanMeal;
use App\Actions\SaveMeal;
use App\Enums\Course;
use App\Enums\IngredientCategory;
use App\Enums\Meal;
use App\Enums\PrepKind;
use App\Enums\Readiness;
use App\Enums\StorageLocation;
use App\Models\CookLog;
use App\Models\Equipment;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\SavedMeal;
use App\Models\ShoppingListItem;
use App\Support\PrepPlan;
use App\Support\PrepTask;
use Carbon\CarbonImmutable;

// A Monday, so the days of the week in the tests are known.
beforeEach(fn () => $this->travelTo('2026-12-07 09:00'));

/**
 * The meal as the pages and tools load it, to say what's on hand for it.
 */
function asLoaded(SavedMeal $meal): SavedMeal
{
    return SavedMeal::query()->withKitchen()->withLastHad()->findOrFail($meal->id);
}

/**
 * Some of an ingredient, on hand in one place.
 */
function gotIn(string $name, StorageLocation $where = StorageLocation::Pantry, string $quantity = '2 lb'): InventoryItem
{
    return InventoryItem::factory()->for(Ingredient::query()->named($name)->sole())->create(['location' => $where, 'quantity' => $quantity]);
}

it('says what a meal is missing across its recipes and its own lines, each ingredient once and never what\'s optional', function () {
    $night = spaghettiNight();

    expect(asLoaded($night))
        ->describeParts()->toBe('Spaghetti sauce, Meatballs, Spaghetti, maybe Parmesan')
        ->and(asLoaded($night)->shortfall())
        ->names()->toBe(['Ground beef', 'Crushed tomatoes', 'Spaghetti'])
        ->readiness()->toBe(Readiness::QuickShop);

    gotIn('Ground beef');
    gotIn('Crushed tomatoes');
    gotIn('Spaghetti');

    expect(asLoaded($night)->shortfall()->readiness())->toBe(Readiness::Ready);
});

it('leaves an optional recipe out of what a meal is missing, and counts the equipment the others need', function () {
    $night = spaghettiNight();
    $salad = Recipe::factory()->create(['name' => 'Side salad']);
    $salad->ingredients()->create(['name' => 'Romaine']);
    $night->recipes()->create(['recipe_id' => $salad->id, 'is_optional' => true, 'sort' => 2]);

    expect(asLoaded($night))
        ->describeParts()->toBe('Spaghetti sauce, Meatballs, maybe Side salad, Spaghetti, maybe Parmesan')
        ->and(asLoaded($night)->shortfall()->names())->not->toContain('Romaine');

    $night->recipes->first()->recipe->equipment()->create(['name' => 'Dutch oven']);

    expect(asLoaded($night)->shortfall())
        ->equipment->toBe(['Dutch oven'])
        ->readiness()->toBe(Readiness::NeedsEquipment);

    Equipment::factory()->create(['name' => 'Dutch oven']);

    expect(asLoaded($night)->shortfall()->readiness())->toBe(Readiness::QuickShop);
});

it('adds up its recipes\' hands-on time and takes the longest of their total times, when they all say', function () {
    $night = spaghettiNight();
    [$sauce, $meatballs] = $night->recipes->map->recipe->all();

    expect($night->fresh()->timeLabel())->toBeNull();

    $sauce->update(['hands_on_minutes' => 15, 'total_minutes' => 90]);

    // The meatballs don't say, so the hands-on time isn't known; the sauce alone takes this long.
    expect($night->fresh())
        ->handsOnMinutes()->toBeNull()
        ->totalMinutes()->toBe(90)
        ->timeLabel()->toBe('1 hr 30 min total');

    $meatballs->update(['hands_on_minutes' => 20]);

    expect($night->fresh())
        ->handsOnMinutes()->toBe(35)
        ->totalMinutes()->toBe(90)
        ->timeLabel()->toBe('35 min hands-on · 1 hr 30 min total');

    $night->update(['hands_on_minutes' => 45, 'total_minutes' => 60]);

    expect($night->fresh()->timeLabel())->toBe('45 min hands-on · 1 hr total');
});

it('makes a recipe of a meal the way the meal says, in the recipe\'s spelling of the variant', function () {
    $salsa = Recipe::factory()->create(['name' => 'Fresh salsa']);
    $salsa->ingredients()->create(['name' => 'Tomatoes']);
    $salsa->variants()->create(['name' => 'Hot'])->ingredients()->create(['name' => 'Habanero']);

    $tacos = SavedMeal::factory()->create(['name' => 'Taco night']);
    $part = $tacos->recipes()->create(['recipe_id' => $salsa->id, 'variant' => ' hot ']);

    expect($part->fresh()->variant)->toBe('Hot')
        ->and(asLoaded($tacos))
        ->describeParts()->toBe('Fresh salsa (Hot)')
        ->and(asLoaded($tacos)->shortfall()->names())->toBe(['Tomatoes', 'Habanero']);

    $part->update(['variant' => 'Smoky']);

    expect($part->fresh()->variant)->toBeNull();
});

it('links a meal\'s own line to the catalog, adding what it hasn\'t got as a one-off', function () {
    Ingredient::factory()->core()->create(['name' => 'Eggs']);
    $breakfast = SavedMeal::factory()->needing('egg', 'Thick-cut bacon')->create(['name' => 'Breakfast for dinner']);

    expect($breakfast->ingredients->pluck('name')->all())->toBe(['Eggs', 'Thick-cut bacon'])
        ->and(Ingredient::query()->named('Thick-cut bacon')->sole()->is_core)->toBeFalse();

    $breakfast->delete();

    expect(RecipeIngredient::query()->count())->toBe(0);
});

it('plans a meal as one entry, with the prep all its recipes and lines need', function () {
    $night = spaghettiNight();
    $night->recipes->first()->recipe->update(['prep_ahead' => [['task' => 'Start the sauce', 'days_before' => 0]]]);
    Ingredient::query()->named('Ground beef')->sole()->update(['category' => IngredientCategory::MeatAndSeafood]);
    gotIn('Ground beef', StorageLocation::Freezer);

    $entry = app(PlanMeal::class)->handle(CarbonImmutable::parse('2026-12-10'), Meal::Dinner, $night);
    $planned = MealPlanEntry::query()->withKitchen()->findOrFail($entry->id);

    expect($planned)
        ->title()->toBe('Spaghetti night')
        ->recipe_id->toBeNull()
        ->isToMake()->toBeTrue()
        ->and($planned->shortfall()->names())->toBe(['Crushed tomatoes', 'Spaghetti'])
        ->and(PrepPlan::forEntry($planned)->map(fn (PrepTask $task): array => [$task->kind, $task->task, $task->on()->toDateString(), $task->for()])->all())->toBe([
            [PrepKind::Thaw, 'Take Ground beef out of the freezer', '2026-12-09', 'Spaghetti night, Thu dinner'],
            [PrepKind::DoAhead, 'Start the sauce', '2026-12-10', 'Spaghetti night, Thu dinner'],
        ]);
});

it('puts what a meal is missing on the shopping list once, adding up what its recipes both call for', function () {
    $night = spaghettiNight();

    expect(app(AddToShoppingList::class)->fromMeal(asLoaded($night)))->toBe(['Ground beef', 'Crushed tomatoes', 'Spaghetti'])
        ->and(ShoppingListItem::query()->orderBy('id')->pluck('quantity', 'name')->all())->toBe([
            'Ground beef' => '1½ lb',
            'Crushed tomatoes' => '1 can',
            'Spaghetti' => '1 lb',
        ]);
});

it('marks a planned meal as made and logs a cook for each recipe but the optional ones', function () {
    $night = spaghettiNight();
    $salad = Recipe::factory()->create(['name' => 'Side salad']);
    $night->recipes()->create(['recipe_id' => $salad->id, 'is_optional' => true, 'sort' => 2]);
    $entry = app(PlanMeal::class)->handle(today(), Meal::Lunch, $night);

    $logged = app(LogMeal::class)->handle($night->fresh(), today());

    expect($logged['entry']->id)->toBe($entry->id)
        ->and($entry->fresh())
        ->isMade()->toBeTrue()
        ->isToMake()->toBeFalse()
        ->and($logged['logs']->map(fn (CookLog $log): string => $log->recipe->name)->all())->toBe(['Spaghetti sauce', 'Meatballs'])
        ->and($salad->cookLogs()->count())->toBe(0)
        ->and(MealPlanEntry::query()->count())->toBe(1);
});

it('adds a made entry for a meal that wasn\'t planned, and logs only the recipes it\'s told were made', function () {
    $night = spaghettiNight();
    $sauce = $night->recipes->first()->recipe;

    $logged = app(LogMeal::class)->handle($night, CarbonImmutable::parse('2026-12-05'), [$sauce->id]);

    expect($logged['entry'])
        ->meal->toBe(Meal::Dinner)
        ->isMade()->toBeTrue()
        ->planned_on->toDateString()->toBe('2026-12-05')
        ->and(CookLog::query()->sole())
        ->recipe_id->toBe($sauce->id)
        ->cooked_on->toDateString()->toBe('2026-12-05')
        ->and(asLoaded($night)->lastHadOn()?->toDateString())->toBe('2026-12-05');
});

it('puts the meal never had first, then the one had longest ago', function () {
    $tacos = SavedMeal::factory()->create(['name' => 'Taco night']);
    $stew = SavedMeal::factory()->create(['name' => 'Beef stew']);
    $pizza = SavedMeal::factory()->create(['name' => 'Pizza']);

    app(LogMeal::class)->handle($tacos, CarbonImmutable::parse('2026-12-06'));
    app(LogMeal::class)->handle($stew, CarbonImmutable::parse('2026-11-20'));
    // Planned for tomorrow, not had.
    app(PlanMeal::class)->handle(CarbonImmutable::parse('2026-12-08'), Meal::Dinner, $pizza);

    expect(SavedMeal::query()->inRotation()->withLastHad()->longestSinceHad()->pluck('name')->all())->toBe(['Pizza', 'Beef stew', 'Taco night'])
        ->and($pizza->lastHadOn())->toBeNull()
        ->and($stew->lastHadOn()?->toDateString())->toBe('2026-11-20');
});

it('forgets a meal was made when its entry becomes a recipe, and holds one thing at a time', function () {
    $night = spaghettiNight();
    $tacos = Recipe::factory()->create(['name' => 'Tacos']);
    $entry = app(LogMeal::class)->handle($night, today())['entry'];

    app(PlanMeal::class)->change($entry, ['recipe_id' => $tacos->id]);

    expect($entry->fresh())
        ->title()->toBe('Tacos')
        ->saved_meal_id->toBeNull()
        ->isMade()->toBeFalse();

    app(PlanMeal::class)->change($entry, ['saved_meal_id' => $night->id]);

    expect($entry->fresh())
        ->title()->toBe('Spaghetti night')
        ->recipe_id->toBeNull();
});

it('makes a recipe that\'s a meal by itself one of the meals, once', function () {
    $stew = Recipe::factory()->create(['name' => 'Beef stew', 'course' => Course::Main]);
    $pancakes = Recipe::factory()->create(['name' => 'Pancakes', 'course' => Course::Breakfast]);
    $pancakes->variants()->create(['name' => 'Blueberry']);

    $meal = app(SaveMeal::class)->fromRecipe($stew);
    $again = app(SaveMeal::class)->fromRecipe($stew);
    $breakfast = app(SaveMeal::class)->fromRecipe($pancakes->fresh(), $pancakes->variants()->sole());

    expect($again->id)->toBe($meal->id)
        ->and($meal)
        ->name->toBe('Beef stew')
        ->meal->toBe(Meal::Dinner)
        ->in_rotation->toBeTrue()
        ->and($meal->recipes()->sole()->recipe_id)->toBe($stew->id)
        ->and($breakfast)
        ->meal->toBe(Meal::Breakfast)
        ->describeParts()->toBe('Pancakes (Blueberry)');
});

it('changes only what it\'s given about a meal, replacing the recipes or the lines that are passed', function () {
    $night = spaghettiNight();
    $bread = Recipe::factory()->create(['name' => 'Garlic bread']);

    $saved = app(SaveMeal::class)->handle($night, ['in_rotation' => false], ingredients: [['name' => 'Linguine', 'quantity' => '1 lb']]);

    expect($saved)
        ->name->toBe('Spaghetti night')
        ->in_rotation->toBeFalse()
        ->describeParts()->toBe('Spaghetti sauce, Meatballs, Linguine');

    $saved = app(SaveMeal::class)->handle($night, ['name' => 'Pasta night'], recipes: [['recipe' => $bread, 'is_optional' => true]]);

    expect($saved->describeParts())->toBe('maybe Garlic bread, Linguine');
});
