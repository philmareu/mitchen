<?php

use App\Actions\LogMeal as LogMealAction;
use App\Enums\Meal;
use App\Mcp\Servers\MitchenServer;
use App\Mcp\Tools\GetMealPlan;
use App\Mcp\Tools\ListMeals;
use App\Mcp\Tools\LogMeal;
use App\Mcp\Tools\PlanMeals;
use App\Mcp\Tools\SaveMeal;
use App\Models\CookLog;
use App\Models\Ingredient;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\SavedMeal;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\Fluent\AssertableJson;

beforeEach(function () {
    // A Monday.
    $this->travelTo('2026-12-07 09:00');

    $this->cook = User::factory()->create();
});

it('lists the meals, the rotation first and the one had longest ago leading, with what each is made of and takes', function () {
    $night = spaghettiNight();
    $tacos = SavedMeal::factory()->create(['name' => 'Taco night']);
    SavedMeal::factory()->resting()->create(['name' => 'Fondue']);
    app(LogMealAction::class)->handle($night, CarbonImmutable::parse('2026-12-01'), []);
    [$sauce, $meatballs] = $night->recipes->map->recipe->all();

    MitchenServer::actingAs($this->cook)
        ->tool(ListMeals::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('meals', 3)
            ->where('meals.0.name', 'Taco night')
            ->where('meals.0.last_had', null)
            ->where('meals.0.readiness', 'ready')
            ->has('meals.1', fn (AssertableJson $meal) => $meal
                ->where('id', $night->id)
                ->where('name', 'Spaghetti night')
                ->where('usually_for', 'dinner')
                ->where('in_rotation', true)
                ->where('last_had', '2026-12-01')
                ->where('recipes', [
                    ['recipe_id' => $sauce->id, 'name' => 'Spaghetti sauce', 'variant' => null, 'optional' => false],
                    ['recipe_id' => $meatballs->id, 'name' => 'Meatballs', 'variant' => null, 'optional' => false],
                ])
                ->where('ingredients', [
                    ['name' => 'Spaghetti', 'quantity' => '1 lb', 'optional' => false, 'on_hand' => 'out'],
                    ['name' => 'Parmesan', 'quantity' => null, 'optional' => true, 'on_hand' => 'out'],
                ])
                ->where('hands_on_minutes', null)
                ->where('total_minutes', null)
                ->where('notes', null)
                ->where('readiness', 'quick_shop')
                ->where('missing', 'Ground beef, Crushed tomatoes, Spaghetti')
                ->where('to_buy', ['Ground beef', 'Crushed tomatoes', 'Spaghetti'])
                ->where('store_cost', ['about' => null, 'no_price_for' => ['Ground beef', 'Crushed tomatoes', 'Spaghetti']]))
            ->where('meals.2.name', 'Fondue')
            ->where('meals.2.in_rotation', false));

    MitchenServer::actingAs($this->cook)
        ->tool(ListMeals::class, ['in_rotation' => false])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('meals', 1)
            ->where('meals.0.name', 'Fondue')
            ->etc());
});

it('adds a meal of recipes and plain ingredients, and says which ingredients were new', function () {
    $salsa = Recipe::factory()->create(['name' => 'Fresh salsa']);
    $salsa->variants()->create(['name' => 'Hot']);
    Ingredient::factory()->create(['name' => 'Corn tortillas']);

    MitchenServer::actingAs($this->cook)
        ->tool(SaveMeal::class, [
            'name' => 'Taco night',
            'usually_for' => 'lunch',
            'notes' => 'Kid likes extra cheese.',
            'recipes' => [['recipe_id' => $salsa->id, 'variant' => 'hot']],
            'ingredients' => [['name' => 'corn tortilla', 'quantity' => '12'], ['name' => 'Queso fresco', 'optional' => true]],
        ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('meal.name', 'Taco night')
            ->where('meal.usually_for', 'lunch')
            ->where('meal.in_rotation', true)
            ->where('meal.notes', 'Kid likes extra cheese.')
            ->where('meal.recipes.0.variant', 'Hot')
            ->where('meal.ingredients.0.name', 'Corn tortillas')
            ->where('meal.ingredients.0.quantity', '12')
            ->where('meal.ingredients.1.optional', true)
            ->where('new_ingredients', ['Queso fresco'])
            ->etc());

    expect(SavedMeal::query()->sole()->meal)->toBe(Meal::Lunch);
});

it('says how long a meal takes from its recipes, unless the meal has times of its own', function () {
    $night = spaghettiNight();
    [$sauce, $meatballs] = $night->recipes->map->recipe->all();
    $sauce->update(['hands_on_minutes' => 15, 'total_minutes' => 90]);
    $meatballs->update(['hands_on_minutes' => 20, 'total_minutes' => 40]);

    MitchenServer::actingAs($this->cook)
        ->tool(ListMeals::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('meals.0.hands_on_minutes', 35)
            ->where('meals.0.total_minutes', 90)
            ->etc());

    MitchenServer::actingAs($this->cook)
        ->tool(SaveMeal::class, ['meal_id' => $night->id, 'hands_on_minutes' => 45, 'total_minutes' => 120])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('meal.hands_on_minutes', 45)
            ->where('meal.total_minutes', 120)
            ->etc());
});

it('says about what a meal and the plan still take at the store, going by what was paid last', function () {
    $night = spaghettiNight();
    $tacos = Recipe::factory()->create(['name' => 'Tacos']);
    $tacos->ingredients()->create(['name' => 'Ground beef', 'quantity' => '8 oz']);
    paid('Ground beef', '1 lb', 5);
    paid('Crushed tomatoes', '1 can', 2.25);

    MitchenServer::actingAs($this->cook)
        ->tool(ListMeals::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('meals.0.store_cost', ['about' => 12.25, 'no_price_for' => ['Spaghetti']])
            ->etc());

    MealPlanEntry::factory()->for($night)->on('2026-12-08')->create(['recipe_id' => null]);
    MealPlanEntry::factory()->for($tacos)->on('2026-12-09')->create();
    MealPlanEntry::factory()->words('Leftovers')->on('2026-12-10')->create();

    // Two pounds of ground beef between them, a can of tomatoes, and spaghetti at no known price.
    MitchenServer::actingAs($this->cook)
        ->tool(GetMealPlan::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('days.1.dinner.0.store_cost', ['about' => 12.25, 'no_price_for' => ['Spaghetti']])
            ->where('days.2.dinner.0.store_cost', ['about' => 5, 'no_price_for' => []])
            ->where('days.3.dinner.0.store_cost', null)
            ->where('store_cost', ['about' => 12.25, 'no_price_for' => ['Spaghetti']])
            ->etc());
});

it('changes only what it\'s given about a meal', function () {
    $night = spaghettiNight();

    MitchenServer::actingAs($this->cook)
        ->tool(SaveMeal::class, ['meal_id' => $night->id, 'in_rotation' => false, 'ingredients' => [['name' => 'Spaghetti', 'quantity' => '2 lb']]])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('meal.name', 'Spaghetti night')
            ->where('meal.in_rotation', false)
            ->has('meal.recipes', 2)
            ->has('meal.ingredients', 1)
            ->where('meal.ingredients.0.quantity', '2 lb')
            ->where('new_ingredients', [])
            ->etc());
});

it('saves nothing about a meal that can\'t be used', function (Closure $arguments, string $error) {
    $night = spaghettiNight();
    $salsa = Recipe::factory()->create(['name' => 'Fresh salsa']);
    $salsa->variants()->create(['name' => 'Hot']);

    MitchenServer::actingAs($this->cook)
        ->tool(SaveMeal::class, $arguments($night, $salsa))
        ->assertHasErrors([$error]);

    expect(SavedMeal::query()->sole())
        ->name->toBe('Spaghetti night')
        ->describeParts()->toBe('Spaghetti sauce, Meatballs, Spaghetti, maybe Parmesan');
})->with([
    'a meal that isn\'t there' => [fn () => ['meal_id' => 999, 'name' => 'Pasta night'], 'Saved meal 999 was not found.'],
    'a name another meal has' => [fn () => ['name' => 'spaghetti night'], 'There\'s already a meal named Spaghetti night'],
    'a recipe that isn\'t there' => [fn (SavedMeal $night) => ['meal_id' => $night->id, 'recipes' => [['recipe_id' => 999]]], 'Recipe 999 was not found.'],
    'a variant the recipe hasn\'t got' => [fn (SavedMeal $night, Recipe $salsa) => ['meal_id' => $night->id, 'recipes' => [['recipe_id' => $salsa->id, 'variant' => 'Smoky']]], 'Fresh salsa has these variants: Hot.'],
    'an ingredient close to one in the catalog' => [fn (SavedMeal $night) => ['meal_id' => $night->id, 'ingredients' => [['name' => 'Spagetti']]], 'the catalog has Spaghetti'],
]);

it('saves an ingredient close to one in the catalog once the cook confirms it\'s new', function () {
    $night = spaghettiNight();

    MitchenServer::actingAs($this->cook)
        ->tool(SaveMeal::class, ['meal_id' => $night->id, 'ingredients' => [['name' => 'Spaghettini']], 'new_ingredients' => ['Spaghettini']])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('meal.ingredients.0.name', 'Spaghettini')
            ->where('new_ingredients', ['Spaghettini'])
            ->etc());
});

it('marks a meal as had and gives back the cook log entries to add thoughts to', function () {
    $night = spaghettiNight();
    $entry = MealPlanEntry::factory()->for($night)->on('2026-12-06', Meal::Lunch)->create(['recipe_id' => null]);
    $sauce = $night->recipes->first()->recipe;

    MitchenServer::actingAs($this->cook)
        ->tool(LogMeal::class, ['saved_meal_id' => $night->id, 'date' => '2026-12-06', 'recipes_made' => [$sauce->id]])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('entry.entry_id', $entry->id)
            ->where('entry.made', true)
            ->where('entry.saved_meal_id', $night->id)
            ->where('cook_logs', [['cook_log_id' => CookLog::query()->sole()->id, 'recipe_id' => $sauce->id, 'recipe' => 'Spaghetti sauce', 'variant' => null]])
            ->etc());

    MitchenServer::actingAs($this->cook)
        ->tool(LogMeal::class, ['saved_meal_id' => $night->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('entry.date', '2026-12-07')
            ->where('entry.meal', 'dinner')
            ->has('cook_logs', 2)
            ->etc());
});

it('logs nothing for a meal that isn\'t there or a recipe that isn\'t in it', function (Closure $arguments, string $error) {
    $night = spaghettiNight();
    $other = Recipe::factory()->create(['name' => 'Tacos']);

    MitchenServer::actingAs($this->cook)
        ->tool(LogMeal::class, $arguments($night, $other))
        ->assertHasErrors([$error]);

    expect(MealPlanEntry::query()->count())->toBe(0)
        ->and(CookLog::query()->count())->toBe(0);
})->with([
    'a meal that isn\'t there' => [fn () => ['saved_meal_id' => 999], 'Saved meal 999 was not found.'],
    'a recipe that isn\'t in it' => [fn (SavedMeal $night, Recipe $other) => ['saved_meal_id' => $night->id, 'recipes_made' => [$other->id]], 'Spaghetti night has these recipes: Spaghetti sauce'],
]);

it('plans a meal as one entry, and shows it on the plan with what it\'s made of and its prep', function () {
    $night = spaghettiNight();
    $night->recipes->first()->recipe->update(['prep_ahead' => [['task' => 'Start the sauce', 'days_before' => 0]]]);

    MitchenServer::actingAs($this->cook)
        ->tool(PlanMeals::class, ['meals' => [['date' => '2026-12-10', 'meal' => 'dinner', 'saved_meal_id' => $night->id, 'prep_done' => ['start the sauce']]]])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('planned.0.name', 'Spaghetti night')
            ->where('planned.0.saved_meal_id', $night->id)
            ->where('planned.0.recipe_id', null)
            ->where('planned.0.parts', 'Spaghetti sauce, Meatballs, Spaghetti, maybe Parmesan')
            ->where('planned.0.missing', 'Ground beef, Crushed tomatoes, Spaghetti')
            ->where('planned.0.prep.0.task', 'Start the sauce')
            ->where('planned.0.prep.0.done', true)
            ->etc());

    MitchenServer::actingAs($this->cook)
        ->tool(GetMealPlan::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('days.3.dinner.0.saved_meal_id', $night->id)
            ->where('days.3.dinner.0.readiness', 'quick_shop')
            ->where('to_buy', [
                ['name' => 'Ground beef', 'quantity' => '1½ lb', 'for' => ['Spaghetti night (Thu dinner)']],
                ['name' => 'Crushed tomatoes', 'quantity' => '1 can', 'for' => ['Spaghetti night (Thu dinner)']],
                ['name' => 'Spaghetti', 'quantity' => '1 lb', 'for' => ['Spaghetti night (Thu dinner)']],
            ])
            ->etc());
});

it('changes a planned recipe into a meal, and saves nothing for an entry that\'s both or a meal that isn\'t there', function () {
    $night = spaghettiNight();
    $entry = MealPlanEntry::factory()->on('2026-12-09')->create();

    MitchenServer::actingAs($this->cook)
        ->tool(PlanMeals::class, ['meals' => [['entry_id' => $entry->id, 'saved_meal_id' => $night->id, 'recipe_id' => $entry->recipe_id]]])
        ->assertHasErrors(['An entry is a saved meal or a recipe, not both']);

    MitchenServer::actingAs($this->cook)
        ->tool(PlanMeals::class, ['meals' => [['entry_id' => $entry->id, 'saved_meal_id' => 999]]])
        ->assertHasErrors(['Saved meal 999 was not found.']);

    expect($entry->fresh()->saved_meal_id)->toBeNull();

    MitchenServer::actingAs($this->cook)
        ->tool(PlanMeals::class, ['meals' => [['entry_id' => $entry->id, 'saved_meal_id' => $night->id]]])
        ->assertOk();

    expect($entry->fresh())
        ->saved_meal_id->toBe($night->id)
        ->recipe_id->toBeNull();
});
