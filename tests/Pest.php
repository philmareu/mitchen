<?php

use App\Enums\IngredientCategory;
use App\Models\Ingredient;
use App\Models\PurchaseItem;
use App\Models\Recipe;
use App\Models\SavedMeal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

function actingAsCook(): User
{
    $user = User::factory()->create();

    test()->actingAs($user);

    return $user;
}

/**
 * A staple the cook makes from a recipe of the same name, which takes a red onion: a pint a
 * batch, ready three days after it's made, and none in the kitchen yet.
 *
 * @param  array<string, mixed>  $ingredient
 */
function homemadeStaple(string $name = 'Pickled red onions', array $ingredient = []): Ingredient
{
    $recipe = Recipe::factory()->create(['name' => $name]);
    $recipe->ingredients()->create(['name' => 'Red onion', 'quantity' => '1 large']);

    return Ingredient::factory()->core()->homemade(3)->create([
        'name' => $name,
        'category' => IngredientCategory::CannedAndJarred,
        'made_from_recipe_id' => $recipe->id,
        'batch' => '1 pint',
        ...$ingredient,
    ]);
}

/**
 * "Spaghetti night", one of the cook's meals and in the rotation: the sauce recipe (a pound of
 * ground beef, a can of crushed tomatoes), the meatball recipe (half a pound more ground beef)
 * and, as its own lines, a pound of spaghetti and maybe Parmesan. None of it is in the kitchen yet.
 *
 * @param  array<string, mixed>  $meal
 */
function spaghettiNight(array $meal = []): SavedMeal
{
    $sauce = Recipe::factory()->create(['name' => 'Spaghetti sauce']);
    $sauce->ingredients()->create(['name' => 'Ground beef', 'quantity' => '1 lb', 'sort' => 0]);
    $sauce->ingredients()->create(['name' => 'Crushed tomatoes', 'quantity' => '1 can', 'sort' => 1]);

    $meatballs = Recipe::factory()->create(['name' => 'Meatballs']);
    $meatballs->ingredients()->create(['name' => 'Ground beef', 'quantity' => '8 oz']);

    $night = SavedMeal::factory()->of($sauce, $meatballs)->create(['name' => 'Spaghetti night', ...$meal]);
    $night->ingredients()->create(['name' => 'Spaghetti', 'quantity' => '1 lb', 'sort' => 0]);
    $night->ingredients()->create(['name' => 'Parmesan', 'is_optional' => true, 'sort' => 1]);

    return $night;
}

/**
 * What some of an ingredient cost the last time it was bought: the line of a purchase. The
 * ingredient has to be in the catalog already for the line to be linked to it.
 */
function paid(string $name, string $quantity, ?float $price): PurchaseItem
{
    return PurchaseItem::factory()->create(['name' => $name, 'quantity' => $quantity, 'price' => $price]);
}

/**
 * A recipe as an assistant sends it to add-recipe or update-recipe.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function sentRecipe(array $overrides = []): array
{
    return [
        'name' => 'Corn tortillas',
        'source' => 'Back of the masa bag',
        'cuisine' => 'Mexican',
        'course' => 'bread',
        'protein' => null,
        'diets' => ['vegan', 'gluten_free'],
        'tags' => [],
        'servings' => 16,
        'ingredients' => [
            ['quantity' => '2 cups', 'name' => 'Masa harina', 'note' => null, 'optional' => false, 'category' => 'baking'],
            ['quantity' => '1½ cups', 'name' => 'Water', 'note' => 'warm', 'optional' => false, 'category' => 'beverages'],
            ['quantity' => '½ tsp', 'name' => 'Kosher salt', 'note' => null, 'optional' => false, 'category' => 'spices_and_herbs'],
        ],
        'substitutes' => [],
        'variants' => [],
        'equipment' => ['Tortilla press'],
        'steps' => ['Mix the masa, water and salt into a soft dough.', 'Press into rounds and cook on a hot skillet, about 1 minute a side.'],
        'notes' => null,
        ...$overrides,
    ];
}

/**
 * A real (1×1) JPEG, so MIME detection works without GD.
 */
function fakeReceiptPhoto(string $name = 'receipt.jpg'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, base64_decode(
        '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=',
    ));
}
