<?php

use App\Enums\IngredientCategory;
use App\Enums\Meal;
use App\Enums\StorageLocation;
use App\Filament\Pages\MealPlan;
use App\Filament\Resources\Recipes\Pages\ViewRecipe;
use App\Models\CookLog;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\ShoppingListItem;
use App\Support\PrepPlan;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

beforeEach(function () {
    // A Monday.
    $this->travelTo('2026-12-07 09:00');

    actingAsCook();
});

/**
 * A recipe with one ingredient that's only in the freezer, planned for dinner on a day.
 */
function frozenDinner(string $on): MealPlanEntry
{
    $recipe = Recipe::factory()->create(['name' => 'Coconut curry']);
    $recipe->ingredients()->create(['name' => 'Chicken thighs', 'quantity' => '2 lb']);

    $chicken = Ingredient::query()->named('Chicken thighs')->sole();
    $chicken->update(['category' => IngredientCategory::MeatAndSeafood]);

    InventoryItem::factory()->for($chicken)->create(['location' => StorageLocation::Freezer, 'quantity' => '2 lb']);

    return MealPlanEntry::factory()->for($recipe)->on($on)->create();
}

it('shows a week from today with what\'s planned, the open meals and the prep on its day', function () {
    frozenDinner('2026-12-09');
    MealPlanEntry::factory()->words('Leftover soup')->on('2026-12-08', Meal::Lunch)->create(['note' => 'From Sunday']);
    MealPlanEntry::factory()->words('Next week\'s roast')->on('2026-12-14')->create();

    $this->get(MealPlan::getUrl())
        ->assertOk()
        ->assertSeeInOrder(['Mon, Dec 7', 'Sun, Dec 13'])
        ->assertSeeInOrder(['Today', 'Plan breakfast', 'Tuesday', 'Leftover soup', 'From Sunday', 'Take Chicken thighs out of the freezer', 'For Coconut curry, Wed dinner', 'Wednesday', 'Coconut curry', 'Ready to cook'])
        ->assertDontSee('roast');
});

it('sends guests to the login page', function () {
    auth()->logout();

    $this->get(MealPlan::getUrl())->assertRedirect('/login');
});

it('plans a recipe for the meal that was clicked', function () {
    $recipe = Recipe::factory()->create(['name' => 'Salsa', 'servings' => 4]);
    $recipe->variants()->create(['name' => 'Hot']);

    livewire(MealPlan::class)
        ->mountAction(TestAction::make('plan')->arguments(['date' => '2026-12-09', 'meal' => 'lunch']))
        ->assertSchemaStateSet(['planned_on' => '2026-12-09', 'meal' => Meal::Lunch, 'scale' => '1'])
        ->setActionData(['recipe_id' => $recipe->id, 'variant' => 'Hot', 'scale' => '2', 'note' => 'For the tacos'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertSee('Salsa');

    expect(MealPlanEntry::query()->sole())
        ->planned_on->toDateString()->toBe('2026-12-09')
        ->meal->toBe(Meal::Lunch)
        ->recipe_id->toBe($recipe->id)
        ->variant->toBe('Hot')
        ->scale->toBe(2.0)
        ->note->toBe('For the tacos');
});

it('plans just words, and needs a recipe or words', function () {
    livewire(MealPlan::class)
        ->callAction(TestAction::make('plan')->arguments(['date' => '2026-12-08', 'meal' => 'dinner']), ['name' => ''])
        ->assertHasFormErrors(['recipe_id' => 'required_without_all'])
        ->setActionData(['name' => 'Out for pizza'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(MealPlanEntry::query()->sole())
        ->title()->toBe('Out for pizza')
        ->recipe_id->toBeNull()
        ->meal->toBe(Meal::Dinner);
});

it('starts a meal planned from the header on today', function () {
    livewire(MealPlan::class)
        ->mountAction('planMeal')
        ->assertSchemaStateSet(['planned_on' => '2026-12-07', 'meal' => Meal::Dinner]);
});

it('moves a planned meal to another day and meal', function () {
    $entry = MealPlanEntry::factory()->words('Leftovers')->on('2026-12-08', Meal::Lunch)->create();

    livewire(MealPlan::class)
        ->mountAction(TestAction::make('editEntry')->arguments(['entry' => $entry->id]))
        ->assertSchemaStateSet(['planned_on' => '2026-12-08', 'meal' => Meal::Lunch, 'name' => 'Leftovers'])
        ->setActionData(['planned_on' => '2026-12-10', 'meal' => 'dinner'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($entry->fresh())
        ->planned_on->toDateString()->toBe('2026-12-10')
        ->meal->toBe(Meal::Dinner)
        ->title()->toBe('Leftovers');
});

it('takes a planned meal off the plan', function () {
    $entry = MealPlanEntry::factory()->words('Leftovers')->on('2026-12-08')->create();
    $kept = MealPlanEntry::factory()->words('Sandwiches')->on('2026-12-08', Meal::Lunch)->create();

    livewire(MealPlan::class)
        ->callAction([
            TestAction::make('editEntry')->arguments(['entry' => $entry->id]),
            TestAction::make('remove'),
        ]);

    expect(MealPlanEntry::query()->pluck('id')->all())->toBe([$kept->id]);
});

it('logs a planned recipe as made and marks the meal', function () {
    $entry = MealPlanEntry::factory()->on('2026-12-07')->create();

    livewire(MealPlan::class)
        ->mountAction(TestAction::make('madeIt')->arguments(['entry' => $entry->id]))
        ->assertSchemaStateSet(['cooked_on' => '2026-12-07'])
        ->setActionData(['thoughts' => 'Good.', 'next_time' => 'More lime.'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertSee('Made');

    $log = CookLog::query()->sole();

    expect($log)
        ->recipe_id->toBe($entry->recipe_id)
        ->next_time->toBe('More lime.')
        ->and($entry->fresh()->cook_log_id)->toBe($log->id);
});

it('marks the meal as made when it was made on another day than planned', function () {
    $entry = MealPlanEntry::factory()->on('2026-12-06')->create();

    livewire(MealPlan::class)
        ->callAction(TestAction::make('madeIt')->arguments(['entry' => $entry->id]), ['cooked_on' => '2026-12-07']);

    expect($entry->fresh()->isMade())->toBeTrue();
});

it('moves what was thawing to the fridge when its task is ticked off', function () {
    $entry = frozenDinner('2026-12-09');
    $task = PrepPlan::forEntry(MealPlanEntry::query()->withKitchen()->findOrFail($entry->id))->sole();

    livewire(MealPlan::class)
        ->assertSee('Take Chicken thighs out of the freezer')
        ->callAction(TestAction::make('finishTask')->arguments(['task' => $task->key()]))
        ->assertDontSee('Take Chicken thighs out of the freezer')
        ->assertDispatched('inventory-updated');

    expect(InventoryItem::query()->sole()->location)->toBe(StorageLocation::Fridge);
});

it('ticks one of the recipe\'s own tasks off and on again', function () {
    $entry = MealPlanEntry::factory()
        ->for(Recipe::factory()->create(['prep_ahead' => [['task' => 'Brine the chicken', 'days_before' => 1]]]))
        ->on('2026-12-09')
        ->create();
    $task = PrepPlan::forEntry($entry)->sole();

    livewire(MealPlan::class)
        ->assertSeeInOrder(['Tuesday', 'Brine the chicken', 'Wednesday'])
        ->callAction(TestAction::make('finishTask')->arguments(['task' => $task->key()]))
        ->assertSee('Not done yet');

    expect($entry->fresh()->prep_done)->toBe(['Brine the chicken']);

    livewire(MealPlan::class)->callAction(TestAction::make('undoTask')->arguments(['task' => $task->key()]));

    expect($entry->fresh()->prep_done)->toBeNull();
});

it('adds what the planned meals are missing to the shopping list', function () {
    $recipe = Recipe::factory()->create(['name' => 'Tacos']);
    $recipe->ingredients()->create(['name' => 'Limes', 'quantity' => '2']);
    $recipe->ingredients()->create(['name' => 'Cilantro', 'quantity' => '1 bunch']);
    MealPlanEntry::factory()->for($recipe)->on('2026-12-09')->create();

    $limes = (string) Ingredient::query()->named('Limes')->sole()->id;
    $cilantro = (string) Ingredient::query()->named('Cilantro')->sole()->id;

    livewire(MealPlan::class)
        ->mountAction('addToShoppingList')
        ->assertSchemaStateSet(['needs' => [$limes, $cilantro]])
        ->setActionData(['needs' => [$limes]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(ShoppingListItem::query()->pluck('quantity', 'name')->all())->toBe(['Limes' => '2']);
});

it('has nothing to add to the shopping list when the planned meals have it all', function () {
    MealPlanEntry::factory()->words('Leftovers')->on('2026-12-09')->create();

    livewire(MealPlan::class)->assertActionDisabled('addToShoppingList');
});

it('pages a week earlier and later, and back to today', function () {
    MealPlanEntry::factory()->words('Next week\'s roast')->on('2026-12-14')->create();

    livewire(MealPlan::class)
        ->assertDontSee('roast')
        ->assertActionHidden('today')
        ->callAction('later')
        ->assertSet('from', '2026-12-14')
        ->assertSee('roast')
        ->assertSee('Mon, Dec 14')
        ->callAction('today')
        ->assertSet('from', null)
        ->callAction('earlier')
        ->assertSet('from', '2026-11-30');
});

it('falls back to today for a first day it can\'t read', function () {
    livewire(MealPlan::class, ['from' => 'next tuesday'])
        ->assertSee('Mon, Dec 7');
});

it('plans a recipe from its page, as the variant and scale it shows', function () {
    $recipe = Recipe::factory()->create(['name' => 'Pancakes', 'course' => 'breakfast', 'prep_ahead' => [['task' => 'Mix the batter', 'days_before' => 1]]]);
    $blueberry = $recipe->variants()->create(['name' => 'Blueberry']);

    livewire(ViewRecipe::class, ['record' => $recipe->getRouteKey()])
        ->set('variant', $blueberry->id)
        ->set('scale', 2)
        ->mountAction('plan')
        ->assertSchemaStateSet(['planned_on' => '2026-12-07', 'meal' => Meal::Breakfast])
        ->setActionData(['planned_on' => '2026-12-12'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Planned for Sat breakfast');

    expect(MealPlanEntry::query()->sole())
        ->recipe_id->toBe($recipe->id)
        ->planned_on->toDateString()->toBe('2026-12-12')
        ->meal->toBe(Meal::Breakfast)
        ->variant->toBe('Blueberry')
        ->scale->toBe(2.0);
});
