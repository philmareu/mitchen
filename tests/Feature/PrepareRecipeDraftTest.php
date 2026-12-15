<?php

use App\Actions\PrepareRecipeDraft;
use App\Enums\Course;
use App\Enums\Diet;
use App\Enums\IngredientCategory;
use App\Models\Equipment;
use App\Models\Ingredient;
use App\Models\Recipe;

it('tidies a recipe, taking catalog and equipment spellings', function () {
    Ingredient::factory()->create(['name' => 'Kosher salt']);
    Ingredient::factory()->create(['name' => 'Limes']);
    Equipment::factory()->create(['name' => 'Cast iron skillet']);

    $draft = app(PrepareRecipeDraft::class)->handle(sentRecipe([
        'name' => ' Corn tortillas ',
        'source' => ' ',
        'servings' => 'lots',
        'ingredients' => [
            ['quantity' => ' 2 cups ', 'name' => 'masa harina', 'note' => '', 'optional' => false, 'category' => 'baking'],
            ['quantity' => null, 'name' => 'kosher SALT', 'note' => 'to taste', 'optional' => 'yes', 'category' => 'nonsense'],
            ['quantity' => '1', 'name' => ' ', 'note' => null, 'optional' => false, 'category' => 'other'],
            ['quantity' => null, 'name' => 'Lime', 'note' => 'for serving', 'optional' => true, 'category' => 'produce'],
            'a stray string',
        ],
        'equipment' => ['cast iron skillet', 'Tortilla press', 'tortilla press', ''],
        'steps' => ['Mix.', ' ', 'Press and cook.'],
    ]));

    expect($draft)
        ->name->toBe('Corn tortillas')
        ->source->toBeNull()
        ->servings->toBeNull()
        ->equipment->toBe(['Cast iron skillet', 'Tortilla press'])
        ->steps->toBe(['Mix.', 'Press and cook.'])
        ->and($draft->ingredients)->toHaveCount(3);

    [$masa, $salt, $lime] = $draft->ingredients;

    expect($masa)
        ->name->toBe('Masa harina')
        ->quantity->toBe('2 cups')
        ->note->toBeNull()
        ->category->toBe(IngredientCategory::Baking);

    expect($salt)
        ->name->toBe('Kosher salt')
        ->quantity->toBeNull()
        ->note->toBe('to taste')
        ->isOptional->toBeFalse()
        ->category->toBe(IngredientCategory::Other);

    expect($lime)->name->toBe('Limes')->isOptional->toBeTrue();
});

it('keeps how the recipe is described, dropping what it doesn\'t know', function () {
    $prepare = app(PrepareRecipeDraft::class);

    expect($prepare->handle(sentRecipe([
        'cuisine' => ' Tex-Mex ',
        'course' => 'brunch',
        'protein' => 'bison',
        'diets' => ['vegan', 'paleo', 'vegan', 'dairy_free'],
        'tags' => ['weeknight', ' ', 'Weeknight', 'Game day'],
    ])))
        ->cuisine->toBe('Tex-Mex')
        ->course->toBeNull()
        ->protein->toBeNull()
        ->diets->toBe([Diet::Vegan, Diet::DairyFree])
        ->tags->toBe(['weeknight', 'Game day']);

    expect($prepare->handle(sentRecipe()))->course->toBe(Course::Bread);
});

it('finds no recipe in one with no ingredients or steps, and names one that has no name', function () {
    $prepare = app(PrepareRecipeDraft::class);

    expect($prepare->handle(sentRecipe(['name' => '', 'ingredients' => [], 'equipment' => [], 'steps' => []]))->isEmpty())->toBeTrue();
    expect($prepare->handle(sentRecipe(['name' => '', 'servings' => 0])))->name->toBe('Untitled recipe')->servings->toBeNull();
    expect($prepare->handle(['name' => 'Soup', 'ingredients' => 'none', 'steps' => null]))->isEmpty()->toBeTrue()->ingredients->toBe([])->equipment->toBe([]);
});

it('keeps what\'s done ahead as a task and a number of days, dropping what isn\'t one', function () {
    $draft = app(PrepareRecipeDraft::class)->handle(sentRecipe(['prep_ahead' => [
        ['task' => ' Brine the chicken ', 'days_before' => '1'],
        ['task' => 'Start the slow cooker'],
        ['task' => 'Dry age the beef', 'days_before' => 400],
        ['task' => ' ', 'days_before' => 2],
        'a stray string',
    ]]));

    expect($draft->prepAhead)->toBe([
        ['task' => 'Brine the chicken', 'days_before' => 1],
        ['task' => 'Start the slow cooker', 'days_before' => 0],
        ['task' => 'Dry age the beef', 'days_before' => 60],
    ])->and($draft->attributes()['prep_ahead'])->toBe($draft->prepAhead);
});

it('keeps how long a recipe takes, dropping a time that isn\'t a positive number', function () {
    $prepare = app(PrepareRecipeDraft::class);

    expect($prepare->handle(sentRecipe(['hands_on_minutes' => 25, 'total_minutes' => '70'])))
        ->handsOnMinutes->toBe(25)
        ->totalMinutes->toBe(70)
        ->and($prepare->handle(sentRecipe(['hands_on_minutes' => 0, 'total_minutes' => 'an hour'])))
        ->handsOnMinutes->toBeNull()
        ->totalMinutes->toBeNull()
        ->and($prepare->handle(sentRecipe(['total_minutes' => 999_999]))->attributes())
        ->toMatchArray(['hands_on_minutes' => null, 'total_minutes' => Recipe::MAX_MINUTES]);
});
