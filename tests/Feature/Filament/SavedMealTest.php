<?php

use App\Actions\LogMeal;
use App\Actions\SaveMeal;
use App\Enums\Course;
use App\Enums\Meal;
use App\Filament\Pages\MealPlan;
use App\Filament\Resources\Recipes\Pages\ViewRecipe;
use App\Filament\Resources\SavedMeals\Pages\ManageSavedMeals;
use App\Filament\Resources\SavedMeals\SavedMealResource;
use App\Filament\Widgets\Rotation;
use App\Models\CookLog;
use App\Models\Ingredient;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\SavedMeal;
use App\Models\ShoppingListItem;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

beforeEach(function () {
    // A Monday.
    $this->travelTo('2026-12-07 09:00');

    actingAsCook();
});

it('adds a meal of recipes and plain ingredients', function () {
    $salsa = Recipe::factory()->create(['name' => 'Fresh salsa']);
    $salsa->variants()->create(['name' => 'Hot']);
    $rice = Recipe::factory()->create(['name' => 'Rice']);

    livewire(ManageSavedMeals::class)
        ->callAction('create', data: [
            'name' => 'Taco night',
            'meal' => Meal::Dinner,
            'recipes' => [
                ['recipe_id' => $salsa->id, 'variant' => 'Hot', 'is_optional' => false],
                ['recipe_id' => $rice->id, 'variant' => null, 'is_optional' => true],
            ],
            'ingredients' => [
                ['quantity' => '12', 'name' => 'Corn tortillas', 'is_optional' => false],
            ],
            'notes' => 'Kid likes extra cheese.',
        ])
        ->assertHasNoFormErrors();

    expect(SavedMeal::query()->sole())
        ->name->toBe('Taco night')
        ->in_rotation->toBeTrue()
        ->notes->toBe('Kid likes extra cheese.')
        ->describeParts()->toBe('Fresh salsa (Hot), maybe Rice, Corn tortillas')
        ->and(Ingredient::query()->named('Corn tortillas')->exists())->toBeTrue();
});

it('needs a name no other meal has', function () {
    SavedMeal::factory()->create(['name' => 'Taco night']);

    livewire(ManageSavedMeals::class)
        ->callAction('create', data: ['name' => 'Taco night'])
        ->assertHasFormErrors(['name' => 'unique'])
        ->setActionData(['name' => ''])
        ->callMountedAction()
        ->assertHasFormErrors(['name' => 'required']);

    expect(SavedMeal::query()->count())->toBe(1);
});

it('lists the rotation first, the meal had longest ago leading, with what each takes', function () {
    $night = spaghettiNight();
    $tacos = SavedMeal::factory()->create(['name' => 'Taco night']);
    $resting = SavedMeal::factory()->resting()->create(['name' => 'Fondue']);
    app(LogMeal::class)->handle($tacos, CarbonImmutable::parse('2026-12-01'));

    livewire(ManageSavedMeals::class)
        ->assertCanSeeTableRecords([$night, $tacos, $resting], inOrder: true)
        ->assertTableColumnHasDescription('name', 'Spaghetti sauce, Meatballs, Spaghetti, maybe Parmesan', $night)
        ->assertTableColumnHasDescription('ready', 'Ground beef, Crushed tomatoes, Spaghetti', $night)
        ->assertTableColumnStateSet('last_had_on', '2026-12-01 00:00:00', $tacos)
        ->call('updateTableColumnState', 'in_rotation', (string) $night->id, false);

    expect($night->fresh()->in_rotation)->toBeFalse();
});

it('plans a meal from its row', function () {
    $night = spaghettiNight(['meal' => Meal::Lunch]);

    livewire(ManageSavedMeals::class)
        ->mountAction(TestAction::make('plan')->table($night))
        ->assertSchemaStateSet(['planned_on' => '2026-12-07', 'meal' => Meal::Lunch])
        ->setActionData(['planned_on' => '2026-12-10', 'meal' => Meal::Dinner, 'note' => 'Grandma is over'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Planned for Thu dinner');

    expect(MealPlanEntry::query()->sole())
        ->saved_meal_id->toBe($night->id)
        ->meal->toBe(Meal::Dinner)
        ->note->toBe('Grandma is over')
        ->planned_on->toDateString()->toBe('2026-12-10');
});

it('marks a meal as had, logging the recipes that were made', function () {
    $night = spaghettiNight();
    [$sauce, $meatballs] = $night->recipes->map->recipe->all();

    livewire(ManageSavedMeals::class)
        ->mountAction(TestAction::make('hadIt')->table($night))
        ->assertSchemaStateSet(['on' => '2026-12-07', 'recipes' => [(string) $sauce->id, (string) $meatballs->id]])
        ->setActionData(['on' => '2026-12-06', 'recipes' => [(string) $sauce->id]])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Marked Spaghetti night as made for dinner on Sun, Dec 6');

    expect(MealPlanEntry::query()->sole())
        ->isMade()->toBeTrue()
        ->planned_on->toDateString()->toBe('2026-12-06')
        ->and(CookLog::query()->sole()->recipe_id)->toBe($sauce->id);
});

it('puts what a meal is missing on the shopping list from its row', function () {
    $night = spaghettiNight();
    $pizza = SavedMeal::factory()->create(['name' => 'Pizza out']);

    livewire(ManageSavedMeals::class)
        ->assertActionHidden(TestAction::make('addToShoppingList')->table($pizza))
        ->callAction(TestAction::make('addToShoppingList')->table($night))
        ->assertNotified('Added Ground beef, Crushed tomatoes and Spaghetti to the shopping list')
        ->assertActionHidden(TestAction::make('addToShoppingList')->table($night));

    expect(ShoppingListItem::query()->count())->toBe(3);
});

it('takes a deleted meal off the plan and leaves its recipes', function () {
    $night = spaghettiNight();
    MealPlanEntry::factory()->for($night)->create(['recipe_id' => null]);

    livewire(ManageSavedMeals::class)
        ->callAction(TestAction::make('delete')->table($night));

    expect(SavedMeal::query()->count())->toBe(0)
        ->and(MealPlanEntry::query()->count())->toBe(0)
        ->and(Recipe::query()->count())->toBe(2);
});

it('plans one of the meals from the meal plan, and shows what it\'s made of', function () {
    $night = spaghettiNight();

    livewire(MealPlan::class)
        ->mountAction(TestAction::make('plan')->arguments(['date' => '2026-12-09', 'meal' => 'dinner']))
        ->setActionData(['saved_meal_id' => $night->id])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertSeeInOrder(['Spaghetti night', 'Spaghetti sauce, Meatballs, Spaghetti, maybe Parmesan', 'A quick shop', 'Ground beef, Crushed tomatoes, Spaghetti']);

    expect(MealPlanEntry::query()->sole())
        ->saved_meal_id->toBe($night->id)
        ->recipe_id->toBeNull()
        ->planned_on->toDateString()->toBe('2026-12-09');
});

it('says how long a meal takes in the list of meals and once it\'s planned', function () {
    $night = spaghettiNight();
    [$sauce, $meatballs] = $night->recipes->map->recipe->all();
    $sauce->update(['hands_on_minutes' => 15, 'total_minutes' => 90]);
    $meatballs->update(['hands_on_minutes' => 20, 'total_minutes' => 40]);

    MealPlanEntry::factory()->for($night)->on('2026-12-09')->create(['recipe_id' => null]);

    livewire(MealPlan::class)
        ->assertSeeInOrder(['Spaghetti night', '35 min hands-on', '1 hr 30 min total']);

    livewire(ManageSavedMeals::class)
        ->assertTableColumnStateSet('time', '35 min hands-on', $night)
        ->assertTableColumnHasDescription('time', '1 hr 30 min total', $night);
});

it('says about what a meal takes at the store in the list of meals, on the plan and for the days shown', function () {
    $night = spaghettiNight();
    $tacos = Recipe::factory()->create(['name' => 'Tacos']);
    $tacos->ingredients()->create(['name' => 'Ground beef', 'quantity' => '8 oz']);
    paid('Ground beef', '1 lb', 5);
    paid('Crushed tomatoes', '1 can', 2.25);

    livewire(ManageSavedMeals::class)
        ->assertTableColumnStateSet('cost', 'About $12', $night)
        ->assertTableColumnHasDescription('cost', 'plus Spaghetti', $night);

    MealPlanEntry::factory()->for($night)->on('2026-12-08')->create(['recipe_id' => null]);
    MealPlanEntry::factory()->for($tacos)->on('2026-12-09')->create();

    // Two pounds of ground beef between them, and a can of tomatoes.
    livewire(MealPlan::class)
        ->assertSee('Mon, Dec 7 – Sun, Dec 13 · At the store: about $12, plus Spaghetti')
        ->assertSeeInOrder(['Spaghetti night', 'At the store: about $12, plus Spaghetti', 'Tacos', 'At the store: about $5']);
});

it('marks a planned meal as made from the plan, with the recipes ticked', function () {
    $night = spaghettiNight();
    $entry = MealPlanEntry::factory()->for($night)->on('2026-12-07')->create(['recipe_id' => null]);
    [$sauce, $meatballs] = $night->recipes->map->recipe->all();

    livewire(MealPlan::class)
        ->mountAction(TestAction::make('madeIt')->arguments(['entry' => $entry->id]))
        ->assertSchemaStateSet(['recipes' => [(string) $sauce->id, (string) $meatballs->id]])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Marked Spaghetti night as made');

    expect($entry->fresh()->isMade())->toBeTrue()
        ->and(CookLog::query()->pluck('recipe_id')->all())->toBe([$sauce->id, $meatballs->id]);
});

it('changes a planned meal into a recipe', function () {
    $night = spaghettiNight();
    $tacos = Recipe::factory()->create(['name' => 'Tacos']);
    $entry = MealPlanEntry::factory()->for($night)->on('2026-12-09')->create(['recipe_id' => null]);

    livewire(MealPlan::class)
        ->mountAction(TestAction::make('editEntry')->arguments(['entry' => $entry->id]))
        ->assertSchemaStateSet(['saved_meal_id' => $night->id, 'recipe_id' => null])
        ->setActionData(['saved_meal_id' => null, 'recipe_id' => $tacos->id])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($entry->fresh())
        ->title()->toBe('Tacos')
        ->saved_meal_id->toBeNull();
});

it('shows the rotation on the dashboard once a meal is in it, the one had longest ago first', function () {
    expect(Rotation::canView())->toBeFalse();

    SavedMeal::factory()->resting()->create(['name' => 'Fondue']);

    expect(Rotation::canView())->toBeFalse();

    $night = spaghettiNight();
    $tacos = SavedMeal::factory()->create(['name' => 'Taco night']);
    app(LogMeal::class)->handle($night, CarbonImmutable::parse('2026-12-05'));
    app(LogMeal::class)->handle($tacos, CarbonImmutable::parse('2026-11-28'));

    expect(Rotation::canView())->toBeTrue();

    livewire(Rotation::class)
        ->assertCanSeeTableRecords([$tacos, $night], inOrder: true)
        ->assertCountTableRecords(2)
        ->callAction(TestAction::make('plan')->table($tacos), data: ['planned_on' => '2026-12-08'])
        ->assertHasNoFormErrors();

    expect(MealPlanEntry::query()->toMake()->sole()->saved_meal_id)->toBe($tacos->id);
});

it('doesn\'t repeat the name of a meal that\'s just the recipe it\'s named after', function () {
    $stew = Recipe::factory()->create(['name' => 'Beef stew']);
    $meal = app(SaveMeal::class)->fromRecipe($stew);
    MealPlanEntry::factory()->for($meal)->on('2026-12-08')->create(['recipe_id' => null]);

    livewire(ManageSavedMeals::class)
        ->assertTableColumnDoesNotHaveDescription('name', 'Beef stew', $meal);

    expect($meal->fresh()->partsLabel())->toBeNull()
        ->and(spaghettiNight()->partsLabel())->toBe('Spaghetti sauce, Meatballs, Spaghetti, maybe Parmesan');
});

it('adds a recipe to the rotation as a meal of its own, the way the page shows it', function () {
    $pancakes = Recipe::factory()->create(['name' => 'Pancakes', 'course' => Course::Breakfast]);
    $blueberry = $pancakes->variants()->create(['name' => 'Blueberry']);

    livewire(ViewRecipe::class, ['record' => $pancakes->getRouteKey()])
        ->set('variant', $blueberry->id)
        ->callAction('addToRotation')
        ->assertNotified('Pancakes is in your rotation')
        ->assertActionHidden('addToRotation');

    expect(SavedMeal::query()->sole())
        ->name->toBe('Pancakes')
        ->meal->toBe(Meal::Breakfast)
        ->in_rotation->toBeTrue()
        ->describeParts()->toBe('Pancakes (Blueberry)');
});

it('lists the meals page for a signed-in cook only', function () {
    $this->get(SavedMealResource::getUrl())->assertOk()->assertSee('No meals yet');

    auth()->logout();

    $this->get(SavedMealResource::getUrl())->assertRedirect('/login');
});
