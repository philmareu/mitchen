<?php

use App\Enums\IngredientCategory;
use App\Enums\Meal;
use App\Enums\StorageLocation;
use App\Mcp\Servers\MitchenServer;
use App\Mcp\Tools\GetMealPlan;
use App\Mcp\Tools\LogCook;
use App\Mcp\Tools\PlanMeals;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\User;
use Illuminate\Testing\Fluent\AssertableJson;

beforeEach(function () {
    // A Monday.
    $this->travelTo('2026-12-07 09:00');

    $this->cook = User::factory()->create();
});

/**
 * A curry whose chicken is only in the freezer, with limes to buy and a task of its own.
 */
function curry(): Recipe
{
    $recipe = Recipe::factory()->create(['name' => 'Coconut curry', 'hands_on_minutes' => 20, 'total_minutes' => 45, 'prep_ahead' => [['task' => 'Marinate the chicken', 'days_before' => 0]]]);
    $recipe->ingredients()->create(['name' => 'Chicken thighs', 'quantity' => '2 lb', 'sort' => 0]);
    $recipe->ingredients()->create(['name' => 'Limes', 'quantity' => '2', 'sort' => 1]);
    $recipe->variants()->create(['name' => 'Mild']);

    $chicken = Ingredient::query()->named('Chicken thighs')->sole();
    $chicken->update(['category' => IngredientCategory::MeatAndSeafood]);
    InventoryItem::factory()->for($chicken)->create(['location' => StorageLocation::Freezer, 'quantity' => '2 lb']);

    return $recipe;
}

it('gives the days with what\'s planned and what\'s open, the prep and what to buy', function () {
    $entry = MealPlanEntry::factory()->for(curry())->on('2026-12-09')->create(['variant' => 'Mild', 'scale' => 2]);
    $leftovers = MealPlanEntry::factory()->words('Leftover curry')->on('2026-12-10', Meal::Lunch)->create();
    MealPlanEntry::factory()->words('Too far off')->on('2026-12-14')->create();

    MitchenServer::actingAs($this->cook)
        ->tool(GetMealPlan::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('from', '2026-12-07')
            ->where('to', '2026-12-13')
            ->has('days', 7)
            ->where('days.0.date', '2026-12-07')
            ->where('days.0.day', 'Monday')
            ->where('days.0.open', ['breakfast', 'lunch', 'dinner'])
            ->where('days.2.open', ['breakfast', 'lunch'])
            ->has('days.2.dinner', 1)
            ->has('days.2.dinner.0', fn (AssertableJson $planned) => $planned
                ->where('entry_id', $entry->id)
                ->where('date', '2026-12-09')
                ->where('meal', 'dinner')
                ->where('name', 'Coconut curry')
                ->where('recipe_id', $entry->recipe_id)
                ->where('saved_meal_id', null)
                ->where('parts', null)
                ->where('variant', 'Mild')
                ->where('scale', 2)
                ->where('hands_on_minutes', 20)
                ->where('total_minutes', 45)
                ->where('note', null)
                ->where('made', false)
                ->where('readiness', 'quick_shop')
                ->where('missing', 'Limes')
                ->where('store_cost', ['about' => null, 'no_price_for' => ['Limes']]))
            ->where('days.3.open', ['breakfast', 'dinner'])
            ->where('days.3.lunch.0.entry_id', $leftovers->id)
            ->where('days.3.lunch.0.name', 'Leftover curry')
            ->where('days.3.lunch.0.readiness', null)
            ->has('prep', 2)
            ->has('prep.0', fn (AssertableJson $task) => $task
                ->where('on', '2026-12-08')
                ->where('due', '2026-12-08')
                ->where('overdue', false)
                ->where('kind', 'thaw')
                ->where('task', 'Take Chicken thighs out of the freezer')
                ->where('detail', '2 lb in the freezer')
                ->where('problem', null)
                ->where('done', false)
                ->where('recipe_id', null)
                ->where('variant', null)
                ->where('for', ['entry_id' => $entry->id, 'name' => 'Coconut curry', 'date' => '2026-12-09', 'meal' => 'dinner']))
            ->where('prep.1.on', '2026-12-09')
            ->where('prep.1.kind', 'do_ahead')
            ->where('prep.1.task', 'Marinate the chicken')
            ->where('to_buy', [['name' => 'Limes', 'quantity' => '4', 'for' => ['Coconut curry (Wed dinner)']]])
            ->etc());
});

it('gives other days when asked', function () {
    MealPlanEntry::factory()->words('Roast')->on('2026-12-14')->create();

    MitchenServer::actingAs($this->cook)
        ->tool(GetMealPlan::class, ['from' => '2026-12-14', 'days' => 2])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('to', '2026-12-15')
            ->has('days', 2)
            ->where('days.0.dinner.0.name', 'Roast')
            ->etc());
});

it('plans a recipe and words, and says what the recipe takes', function () {
    $curry = curry();

    MitchenServer::actingAs($this->cook)
        ->tool(PlanMeals::class, ['meals' => [
            ['date' => '2026-12-09', 'meal' => 'dinner', 'recipe_id' => $curry->id, 'variant' => 'mild', 'scale' => 1.5, 'note' => 'Use the good rice'],
            ['date' => '2026-12-10', 'meal' => 'lunch', 'name' => 'Leftover curry'],
        ]])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('planned', 2)
            ->where('planned.0.name', 'Coconut curry')
            ->where('planned.0.variant', 'Mild')
            ->where('planned.0.scale', 1.5)
            ->where('planned.0.readiness', 'quick_shop')
            ->where('planned.0.missing', 'Limes')
            ->where('planned.0.prep.0.task', 'Take Chicken thighs out of the freezer')
            ->where('planned.0.prep.0.on', '2026-12-08')
            ->where('planned.0.prep.1.task', 'Marinate the chicken')
            ->where('planned.1.name', 'Leftover curry')
            ->where('planned.1.recipe_id', null)
            ->where('planned.1.prep', [])
            ->where('removed', [])
            ->etc());

    expect(MealPlanEntry::query()->inOrder()->get()->map(fn (MealPlanEntry $entry): array => [
        $entry->planned_on->toDateString(), $entry->meal, $entry->title(), $entry->variant, $entry->scale, $entry->note,
    ])->all())->toBe([
        ['2026-12-09', Meal::Dinner, 'Coconut curry', 'Mild', 1.5, 'Use the good rice'],
        ['2026-12-10', Meal::Lunch, 'Leftover curry', null, 1.0, null],
    ]);
});

it('changes only what it\'s given on an entry, ticks its prep off and takes others off the plan', function () {
    $entry = MealPlanEntry::factory()->for(curry())->on('2026-12-09')->create(['variant' => 'Mild', 'note' => 'Use the good rice']);
    $gone = MealPlanEntry::factory()->words('Out for pizza')->on('2026-12-11')->create();

    MitchenServer::actingAs($this->cook)
        ->tool(PlanMeals::class, [
            'meals' => [['entry_id' => $entry->id, 'date' => '2026-12-11', 'prep_done' => ['marinate the chicken']]],
            'remove' => [$gone->id],
        ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('planned.0.entry_id', $entry->id)
            ->where('planned.0.date', '2026-12-11')
            ->where('planned.0.meal', 'dinner')
            ->where('planned.0.variant', 'Mild')
            ->where('planned.0.note', 'Use the good rice')
            ->where('planned.0.prep.1.done', true)
            ->where('removed', ['Out for pizza (2026-12-11)'])
            ->etc());

    expect(MealPlanEntry::query()->sole())
        ->id->toBe($entry->id)
        ->prep_done->toBe(['marinate the chicken']);
});

it('saves nothing when part of a plan can\'t be saved', function (Closure $arguments, string $error) {
    $entry = MealPlanEntry::factory()->for(curry())->on('2026-12-09')->create();

    MitchenServer::actingAs($this->cook)
        ->tool(PlanMeals::class, $arguments($entry))
        ->assertHasErrors([$error]);

    expect(MealPlanEntry::query()->sole())
        ->id->toBe($entry->id)
        ->planned_on->toDateString()->toBe('2026-12-09')
        ->prep_done->toBeNull();
})->with([
    'nothing to do' => [fn () => [], 'Pass meals to add or change, or remove.'],
    'a recipe that isn\'t there' => [
        fn (MealPlanEntry $entry) => ['meals' => [['date' => '2026-12-10', 'meal' => 'lunch', 'name' => 'Soup'], ['date' => '2026-12-10', 'meal' => 'dinner', 'recipe_id' => 999]]],
        'Recipe 999 was not found.',
    ],
    'neither a recipe nor a name' => [
        fn (MealPlanEntry $entry) => ['meals' => [['date' => '2026-12-10', 'meal' => 'dinner']]],
        'Each new meal needs a saved_meal_id, a recipe_id, or a name',
    ],
    'a variant the recipe hasn\'t got' => [
        fn (MealPlanEntry $entry) => ['meals' => [['entry_id' => $entry->id, 'date' => '2026-12-12', 'variant' => 'Hot']]],
        'Coconut curry has these variants: Mild.',
    ],
    'a prep task the recipe hasn\'t got' => [
        fn (MealPlanEntry $entry) => ['meals' => [['entry_id' => $entry->id, 'prep_done' => ['Take the chicken out']]]],
        'Coconut curry has these to do ahead: Marinate the chicken. Thawing is recorded with update-kitchen.',
    ],
    'an entry that isn\'t there' => [
        fn (MealPlanEntry $entry) => ['meals' => [['entry_id' => $entry->id, 'date' => '2026-12-12']], 'remove' => [999]],
        'There is no meal plan entry 999.',
    ],
    'an entry changed and removed' => [
        fn (MealPlanEntry $entry) => ['meals' => [['entry_id' => $entry->id, 'date' => '2026-12-12']], 'remove' => [$entry->id]],
        "can't be changed and removed at once.",
    ],
]);

it('marks the planned meal as made when the cook logs it', function () {
    $entry = MealPlanEntry::factory()->for(curry())->on('2026-12-07')->create();

    MitchenServer::actingAs($this->cook)
        ->tool(LogCook::class, ['recipe_id' => $entry->recipe_id, 'thoughts' => 'Good.'])
        ->assertOk();

    MitchenServer::actingAs($this->cook)
        ->tool(GetMealPlan::class, ['days' => 1])
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('days.0.dinner.0.made', true)
            ->where('days.0.dinner.0.readiness', null)
            ->where('prep', [])
            ->where('to_buy', [])
            ->etc());
});
