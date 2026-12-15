<?php

namespace Database\Seeders;

use App\Actions\AddRecipe;
use App\Actions\LogMeal;
use App\Actions\PlanMeal;
use App\Actions\SaveMeal;
use App\Actions\UpdateHousehold;
use App\Actions\UpdateRecipe;
use App\Enums\Course;
use App\Enums\Diet;
use App\Enums\EquipmentCategory;
use App\Enums\IngredientCategory as Category;
use App\Enums\Meal;
use App\Enums\Protein;
use App\Enums\Sourcing;
use App\Enums\StorageLocation as Location;
use App\Enums\TimeToCook;
use App\Models\Equipment;
use App\Models\Household;
use App\Models\Ingredient;
use App\Models\Purchase;
use App\Models\Recipe;
use App\Models\SavedMeal;
use App\Models\ShoppingListItem;
use App\Models\Store;
use App\Models\User;
use App\Support\RecipeDraft;
use App\Support\RecipeLine;
use App\Support\SubstituteDraft;
use App\Support\VariantDraft;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The demo: one login and a lived-in kitchen to click around.
 *
 *   php artisan migrate --seed    a new database
 *   php artisan db:seed           a database that's already migrated
 *
 * Then sign in as test@example.com / password. That password is public, and anyone
 * who signs in sees the whole kitchen and can approve an MCP client, so the demo only
 * loads where nobody's real kitchen lives: it refuses to run in production, in a
 * database that has any other login, and in a kitchen that already has something in
 * it (the demo, loaded before, included). `php artisan migrate:fresh --seed` starts
 * it over. A real install starts with `php artisan mitchen:install` instead.
 *
 * Every date counts from today, so the demo looks the same whenever it's loaded.
 *
 * The kitchen: staples at every stock level, a few one-off ingredients, some core
 * items that need restocking (one by its own restock point, two with a stock target
 * that says how much to buy), a short shopping list, a few past shops with prices,
 * some equipment (without photos), a few ingredients that take planning to get, and
 * recipes at every stage from ready to cook to needing equipment: one with a
 * substitute and a variant, one with variants, and one with a cook log and a second
 * version, which is also the recipe a homemade staple is made from (pickled red
 * onions: on the restock list to make, not to buy).
 */
class DemoKitchenSeeder extends Seeder
{
    public const string EMAIL = 'test@example.com';

    public const string PASSWORD = 'password';

    public function run(): void
    {
        $this->refuseWhereTheDemoDoesNotBelong();

        DB::transaction(function (): void {
            User::query()->firstOrCreate(['email' => self::EMAIL], [
                'name' => 'Test User',
                'password' => self::PASSWORD,
            ]);

            $this->kitchen();
        });
    }

    /**
     * The demo login's password is public: keep it away from anyone's real kitchen.
     */
    private function refuseWhereTheDemoDoesNotBelong(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException(sprintf(
                'The demo adds the login %s with a password anyone can look up, so it does not run in production. To set up a real install, run `php artisan mitchen:install`.',
                self::EMAIL,
            ));
        }

        if (User::query()->where('email', '!=', self::EMAIL)->exists()) {
            throw new RuntimeException(sprintf(
                'This database already has a real login, and the demo would add %s next to it with a password anyone can look up. The demo is for a database of its own: `php artisan migrate:fresh --seed` deletes everything here and loads it.',
                self::EMAIL,
            ));
        }

        if (Ingredient::query()->exists() || Recipe::query()->exists() || Equipment::query()->exists() || ShoppingListItem::query()->exists() || Store::query()->exists() || SavedMeal::query()->exists() || Household::query()->exists()) {
            throw new RuntimeException('This kitchen already has something in it, and the demo only loads into an empty one. `php artisan migrate:fresh --seed` deletes everything here and loads the demo again.');
        }
    }

    private function kitchen(): void
    {
        // [name, category, core?, location, quantity, expires in days]
        $kitchen = [
            ['Peanut butter', Category::CannedAndJarred, true, Location::Pantry, 'half a jar', null],
            ['Olive oil', Category::OilsAndCondiments, true, Location::Pantry, 'low', null],
            ['Soy sauce', Category::OilsAndCondiments, true, Location::Fridge, 'out', null],
            ['Jasmine rice', Category::GrainsAndPasta, true, Location::Pantry, '2 lb', null],
            ['All-purpose flour', Category::Baking, true, Location::Pantry, 'about half', null],
            ['Kosher salt', Category::SpicesAndHerbs, true, Location::SpiceRack, 'plenty', null],
            ['Ground cumin', Category::SpicesAndHerbs, true, Location::SpiceRack, 'almost out', null],
            ['Eggs', Category::DairyAndEggs, true, Location::Fridge, 'a dozen', 18],
            ['Butter', Category::DairyAndEggs, true, Location::Fridge, '2 sticks', 30],
            ['Milk', Category::DairyAndEggs, true, Location::Fridge, 'half a gallon', 5],
            ['Garlic', Category::Produce, true, Location::Counter, '1 head', null],
            ['Yellow onions', Category::Produce, true, null, null, null],
            ['Chicken thighs', Category::MeatAndSeafood, false, Location::Freezer, '2 lb', 60],
            ['Beef chuck', Category::MeatAndSeafood, false, Location::Freezer, '2 lb', 90],
            ['Coconut milk', Category::CannedAndJarred, false, Location::Pantry, '2 cans', null],
            ['Fresh basil', Category::Produce, false, Location::Fridge, 'a bunch', 3],
            ['Gochujang', Category::OilsAndCondiments, false, Location::Fridge, 'three quarters of a jar', 120],
            ['Lemon juice', Category::Produce, false, Location::Fridge, 'half a bottle', 30],
        ];

        $restockPoints = [
            'Peanut butter' => '¼ jar',
            'Jasmine rice' => '1 lb',
            'Kosher salt' => 'out',
            'Butter' => '2 sticks',
        ];

        $stockTargets = [
            'Olive oil' => '2 bottles',
            'Jasmine rice' => '5 lb',
            'Butter' => '6 sticks',
        ];

        foreach ($kitchen as [$name, $category, $isCore, $location, $quantity, $expiresIn]) {
            $ingredient = Ingredient::firstOrCreate(['name' => $name], [
                'category' => $category,
                'is_core' => $isCore,
                'restock_point' => $restockPoints[$name] ?? null,
                'stock_target' => $stockTargets[$name] ?? null,
            ]);

            if ($location === null) {
                continue;
            }

            $ingredient->inventoryItems()->create([
                'location' => $location,
                'quantity' => $quantity,
                'expires_on' => $expiresIn ? now()->addDays($expiresIn) : null,
            ]);
        }

        // Bought hard, ripening on the counter.
        Ingredient::firstOrCreate(['name' => 'Avocados'], ['category' => Category::Produce])
            ->inventoryItems()
            ->firstOrCreate(['location' => Location::Counter], ['quantity' => '4', 'ready_on' => now()->addDays(3)]);

        ShoppingListItem::firstOrCreate(['name' => 'Lemons'], ['quantity' => '3', 'category' => Category::Produce]);
        ShoppingListItem::firstOrCreate(['name' => 'Paper towels']);

        $this->equipment();
        $this->leadTimes();
        $this->recipes();
        $this->meals();
        // After the recipes and meals, so what was bought for them is linked to their ingredients.
        $this->purchaseHistory();
        $this->mealPlan();
        $this->household();
    }

    /**
     * The meals this household has again and again: groups of recipes and plain ingredients,
     * four in the rotation (one never had, the others had a while ago) and one resting.
     */
    private function meals(): void
    {
        $save = app(SaveMeal::class);
        $recipe = fn (string $name): Recipe => Recipe::query()->where('name', $name)->firstOrFail();

        $save->fromRecipe($recipe('Coconut chicken curry'));

        // [name, usually for, in the rotation?, [[recipe, variant, optional?]], [[ingredient, quantity, optional?]], had days ago]
        $meals = [
            ['Stew night', Meal::Dinner, true, [['Grandma\'s beef stew', null, false]], [['Crusty bread', '1 loaf', true]], 16],
            ['Breakfast for dinner', Meal::Dinner, true, [['Breakfast for dinner', null, false]], [['Bacon', '8 slices', false], ['Potatoes', null, true]], 12],
            ['Taco night', Meal::Dinner, true, [['Black bean tacos', null, false], ['Fresh salsa', 'Kid friendly', false]], [['Tortilla chips', '1 bag', true]], 8],
            ['Pancake breakfast', Meal::Breakfast, false, [['Buttermilk pancakes', 'Blueberry', false]], [['Maple syrup', null, false]], null],
        ];

        foreach ($meals as [$name, $usuallyFor, $inRotation, $recipes, $ingredients, $hadDaysAgo]) {
            $meal = $save->handle(
                null,
                ['name' => $name, 'meal' => $usuallyFor, 'in_rotation' => $inRotation],
                array_map(fn (array $part): array => ['recipe' => $recipe($part[0]), 'variant' => $part[1], 'is_optional' => $part[2]], $recipes),
                array_map(fn (array $line): array => ['name' => $line[0], 'quantity' => $line[1], 'is_optional' => $line[2]], $ingredients),
            );

            if ($hadDaysAgo !== null) {
                app(LogMeal::class)->handle($meal, today()->subDays($hadDaysAgo));
            }
        }
    }

    /**
     * A week's outline with gaps in it: a few dinners from the rotation, one breakfast and a
     * lunch of leftovers. The curry's chicken and the stew's beef are in the freezer, taco
     * night wants a batch of pickled onions made days ahead, and the stew has a task of its
     * own, so there's prep to do.
     */
    private function mealPlan(): void
    {
        $plan = app(PlanMeal::class);
        $recipe = fn (string $name): Recipe => Recipe::query()->where('name', $name)->firstOrFail();
        $meal = fn (string $name): SavedMeal => SavedMeal::query()->where('name', $name)->firstOrFail();

        $plan->handle(today(), Meal::Dinner, $meal('Breakfast for dinner'));
        $plan->handle(today()->addDay(), Meal::Breakfast, $recipe('Buttermilk pancakes'), 'Blueberry');
        $plan->handle(today()->addDay(), Meal::Dinner, $meal('Coconut chicken curry'));
        $plan->handle(today()->addDays(2), Meal::Lunch, 'Leftover curry');
        $plan->handle(today()->addDays(3), Meal::Dinner, $meal('Stew night'));
        $plan->handle(today()->addDays(5), Meal::Dinner, $meal('Taco night'));
    }

    /**
     * Who eats here, and a week with not much time.
     */
    private function household(): void
    {
        app(UpdateHousehold::class)->handle([
            'notes' => "Three of us: two adults and a seven-year-old.\nHe won't eat mushrooms and has just come round to beans.\nWe cook from scratch most nights. Fridays are usually pizza.",
            'week_time' => TimeToCook::Busy,
            'week_note' => 'Out on Thursday.',
        ]);
    }

    /**
     * Ingredients that take planning to get more of.
     */
    private function leadTimes(): void
    {
        // [name, category, sourcing, lead days, months in season]
        $ingredients = [
            ['Gochujang', Category::OilsAndCondiments, Sourcing::HardToFind, 5, null],
            ['Pickled red onions', Category::CannedAndJarred, Sourcing::Homemade, 3, null],
            ['Blueberries', Category::Produce, Sourcing::Seasonal, null, [6, 7, 8]],
        ];

        foreach ($ingredients as [$name, $category, $sourcing, $leadDays, $season]) {
            Ingredient::updateOrCreate(['name' => $name], [
                'category' => $category,
                'sourcing' => $sourcing,
                'lead_days' => $leadDays,
                'season' => $season,
            ]);
        }
    }

    private function equipment(): void
    {
        // [name, category, brand, size, count]
        $equipment = [
            ['Stand mixer', EquipmentCategory::Appliances, 'KitchenAid Artisan', '5 qt', 1],
            ['Slow cooker', EquipmentCategory::Appliances, 'Crock-Pot', '6 qt', 1],
            ['Cast iron skillet', EquipmentCategory::Cookware, 'Lodge', '10 in', 1],
            ['Dutch oven', EquipmentCategory::Cookware, null, '5 qt', 1],
            ['Sheet pan', EquipmentCategory::Bakeware, null, 'Half sheet', 2],
            ['Chef\'s knife', EquipmentCategory::Knives, null, '8 in', 1],
            ['Ladle', EquipmentCategory::Utensils, null, null, 1],
            ['Potato ricer', EquipmentCategory::Tools, null, null, 1],
            ['Tortilla press', EquipmentCategory::Tools, null, '8 in', 1],
            ['Mixing bowls', EquipmentCategory::Prep, null, null, 3],
        ];

        foreach ($equipment as [$name, $category, $brand, $size, $count]) {
            Equipment::firstOrCreate(['name' => $name], [
                'category' => $category,
                'brand' => $brand,
                'size' => $size,
                'count' => $count,
            ]);
        }
    }

    /**
     * Recipes ready to cook, a quick shop away (salsa, tortillas), a bigger shop away (the
     * stew), and one to plan ahead for (tacos with homemade pickled onions).
     */
    private function recipes(): void
    {
        $recipes = [
            new RecipeDraft(
                name: 'Breakfast for dinner',
                cuisine: 'American', course: Course::Breakfast, protein: Protein::Eggs, diets: [Diet::Vegetarian], tags: ['Weeknight'],
                servings: 3,
                handsOnMinutes: 10, totalMinutes: 10,
                ingredients: [
                    new RecipeLine('Eggs', '6'),
                    new RecipeLine('Milk', '2 tbsp'),
                    new RecipeLine('Butter', '1 tbsp'),
                    new RecipeLine('Kosher salt', 'a pinch'),
                    new RecipeLine('Bread', '4 slices', 'toasted', isOptional: true, category: Category::Bakery),
                ],
                equipment: ['Cast iron skillet'],
                steps: [
                    'Whisk the eggs with the milk and salt.',
                    'Melt the butter in the skillet over medium-low heat, add the eggs and stir slowly until just set.',
                ],
                notes: 'Nothing to do ahead. Add bacon or potatoes when there are some.',
            ),
            new RecipeDraft(
                name: 'Corn tortillas',
                cuisine: 'Mexican', course: Course::Bread, diets: [Diet::Vegan, Diet::GlutenFree, Diet::DairyFree],
                source: 'Back of the masa bag',
                servings: 16,
                handsOnMinutes: 30, totalMinutes: 45,
                ingredients: [
                    new RecipeLine('Masa harina', '2 cups', category: Category::Baking),
                    new RecipeLine('Water', '1½ cups', 'warm', category: Category::Other),
                    new RecipeLine('Kosher salt', '½ tsp'),
                ],
                equipment: ['Tortilla press', 'Cast iron skillet'],
                steps: [
                    'Mix the masa harina, water and salt into a soft dough. Cover and rest 10 minutes.',
                    'Roll into 16 balls and press each between two sheets of plastic.',
                    'Cook on a hot dry skillet about 1 minute a side, until spotted.',
                ],
            ),
            new RecipeDraft(
                name: 'Grandma\'s beef stew',
                cuisine: 'American', course: Course::Main, protein: Protein::Beef, diets: [Diet::DairyFree], tags: ['Freezes well'],
                source: 'Grandma\'s card',
                servings: 6,
                handsOnMinutes: 25, totalMinutes: 505,
                ingredients: [
                    new RecipeLine('Beef chuck', '2 lb', 'in 1 inch cubes', category: Category::MeatAndSeafood),
                    new RecipeLine('All-purpose flour', '2 tbsp'),
                    new RecipeLine('Yellow onions', '1', 'chopped'),
                    new RecipeLine('Garlic', '3 cloves', 'minced'),
                    new RecipeLine('Carrots', '3', 'sliced', category: Category::Produce),
                    new RecipeLine('Potatoes', '1½ lb', 'cubed', category: Category::Produce),
                    new RecipeLine('Beef broth', '4 cups', category: Category::CannedAndJarred),
                ],
                equipment: ['Slow cooker'],
                steps: [
                    'Toss the beef with the flour and brown it in batches.',
                    'Put everything in the slow cooker and cook on low 8 hours.',
                ],
                notes: 'Start it before work.',
                prepAhead: [
                    ['task' => 'Brown the beef and get the slow cooker going before work', 'days_before' => 0],
                ],
            ),
            new RecipeDraft(
                name: 'Coconut chicken curry',
                cuisine: 'Thai', course: Course::Main, protein: Protein::Chicken, diets: [Diet::GlutenFree, Diet::DairyFree], tags: ['Weeknight'],
                servings: 4,
                handsOnMinutes: 15, totalMinutes: 40,
                ingredients: [
                    new RecipeLine('Chicken thighs', '2 lb', 'cut up'),
                    new RecipeLine('Coconut milk', '1 can'),
                    new RecipeLine('Garlic', '2 cloves'),
                    new RecipeLine('Ground cumin', '1 tsp'),
                    new RecipeLine('Jasmine rice', '1½ cups'),
                    new RecipeLine('Fresh basil', 'a handful', isOptional: true),
                ],
                equipment: ['Dutch oven'],
                steps: [
                    'Brown the chicken in the Dutch oven, then add the garlic and cumin for a minute.',
                    'Add the coconut milk and simmer 20 minutes. Serve over rice with basil.',
                ],
            ),
            new RecipeDraft(
                name: 'Buttermilk pancakes',
                cuisine: 'American', course: Course::Breakfast, diets: [Diet::Vegetarian],
                source: 'Mom\'s card',
                servings: 4,
                handsOnMinutes: 20, totalMinutes: 30,
                ingredients: [
                    new RecipeLine('All-purpose flour', '1½ cups'),
                    new RecipeLine('Sugar', '2 tbsp', category: Category::Baking),
                    new RecipeLine('Baking soda', '1 tsp', category: Category::Baking),
                    new RecipeLine('Kosher salt', '½ tsp'),
                    new RecipeLine('Buttermilk', '1½ cups', category: Category::DairyAndEggs),
                    new RecipeLine('Eggs', '1'),
                    new RecipeLine('Butter', '3 tbsp', 'melted'),
                ],
                substitutes: [
                    new SubstituteDraft('Buttermilk', [new RecipeLine('Milk', '1½ cups'), new RecipeLine('Lemon juice', '1½ tbsp')], 'Stir and let it sit 5 minutes.'),
                ],
                variants: [
                    new VariantDraft('Blueberry', [new RecipeLine('Blueberries', '1 cup', category: Category::Produce)], 'Drop the berries onto each pancake once it\'s on the griddle.'),
                ],
                equipment: ['Cast iron skillet'],
                steps: [
                    'Whisk the flour, sugar, baking soda and salt.',
                    'Whisk the buttermilk, egg and butter, then stir into the dry ingredients until just mixed. Lumps are fine.',
                    'Cook ¼ cup at a time on a buttered skillet over medium heat, flipping when bubbles form.',
                ],
            ),
            new RecipeDraft(
                name: 'Fresh salsa',
                cuisine: 'Mexican', course: Course::Sauce, diets: [Diet::Vegan, Diet::GlutenFree, Diet::DairyFree],
                servings: 6,
                handsOnMinutes: 15, totalMinutes: 15,
                ingredients: [
                    new RecipeLine('Tomatoes', '4', 'diced', category: Category::Produce),
                    new RecipeLine('Yellow onions', '½', 'finely diced'),
                    new RecipeLine('Jalapeño', '1', 'seeded and minced', category: Category::Produce),
                    new RecipeLine('Garlic', '1 clove', 'minced'),
                    new RecipeLine('Kosher salt', '½ tsp'),
                    new RecipeLine('Cilantro', '¼ cup', 'chopped', isOptional: true, category: Category::Produce),
                ],
                variants: [
                    new VariantDraft('Hot', [new RecipeLine('Jalapeño', '2', 'minced with the seeds'), new RecipeLine('Habanero', '1', 'minced', category: Category::Produce)], 'Wear gloves for the habanero.'),
                    new VariantDraft('Kid friendly', [new RecipeLine('Jalapeño', isLeftOut: true)]),
                ],
                steps: [
                    'Stir everything together.',
                    'Let it sit 15 minutes, then taste for salt.',
                ],
            ),
            new RecipeDraft(
                name: 'Black bean tacos',
                cuisine: 'Mexican', course: Course::Main, protein: Protein::Beans, diets: [Diet::Vegetarian], tags: ['Weeknight'],
                servings: 4,
                handsOnMinutes: 20, totalMinutes: 20,
                ingredients: [
                    new RecipeLine('Black beans', '1 can', 'drained', category: Category::CannedAndJarred),
                    new RecipeLine('Ground cumin', '1 tsp'),
                    new RecipeLine('Corn tortillas', '8', category: Category::Bakery),
                    new RecipeLine('Pickled red onions', '½ cup'),
                    new RecipeLine('Cotija', '¼ cup', 'crumbled', isOptional: true, category: Category::DairyAndEggs),
                    new RecipeLine('Limes', '1', 'in wedges', category: Category::Produce),
                ],
                equipment: ['Cast iron skillet'],
                steps: [
                    'Warm the beans with the cumin and a splash of water, mashing a few.',
                    'Char the tortillas in the dry skillet.',
                    'Fill with the beans, pickled onions and cotija, with lime to squeeze over.',
                ],
                notes: 'The pickled onions take 3 days: make a jar the weekend before.',
            ),
        ];

        foreach ($recipes as $draft) {
            if (! Recipe::query()->where('name', $draft->name)->exists()) {
                app(AddRecipe::class)->handle($draft);
            }
        }

        $this->recipeWithHistory();
    }

    /**
     * Pickled red onions: made once, too sharp, so version 2 has more salt and less vinegar;
     * made again, with a note for next time still waiting.
     */
    private function recipeWithHistory(): void
    {
        if (Recipe::query()->where('name', 'Pickled red onions')->exists()) {
            return;
        }

        $draft = fn (string $vinegar, string $salt): RecipeDraft => new RecipeDraft(
            name: 'Pickled red onions',
            cuisine: 'Mexican',
            course: Course::Sauce,
            diets: [Diet::Vegan, Diet::GlutenFree, Diet::DairyFree],
            servings: 1,
            handsOnMinutes: 10, totalMinutes: 15,
            ingredients: [
                new RecipeLine('Red onion', '1 large', 'thinly sliced', category: Category::Produce),
                new RecipeLine('Apple cider vinegar', $vinegar, category: Category::OilsAndCondiments),
                new RecipeLine('Water', '½ cup'),
                new RecipeLine('Sugar', '1 tbsp', category: Category::Baking),
                new RecipeLine('Kosher salt', $salt),
            ],
            equipment: ['Mason jar'],
            steps: [
                'Pack the onion into the jar.',
                'Warm the vinegar, water, sugar and salt until dissolved, pour over the onion and close the jar.',
                'Refrigerate at least a day. Best after three.',
            ],
            notes: 'Keeps about 2 weeks in the fridge.',
        );

        $recipe = app(AddRecipe::class)->handle($draft('1 cup', '1 tsp'));
        $recipe->forceFill(['created_at' => now()->subDays(20)])->save();

        $first = $recipe->cookLogs()->create([
            'cooked_on' => today()->subDays(14),
            'thoughts' => 'Tasted on day three: too sharp and a little flat.',
            'next_time' => 'More salt, a bit less vinegar.',
        ]);

        app(UpdateRecipe::class)
            ->handle($recipe, $draft('¾ cup', '1½ tsp'), 'More salt and a little less vinegar: the first batch was too sharp.', [$first->id])
            ?->forceFill(['created_at' => now()->subDays(10)])
            ->save();

        $recipe->cookLogs()->create([
            'cooked_on' => today()->subDays(5),
            'thoughts' => 'Much better. Gone in a week.',
            'next_time' => 'Try a few black peppercorns in the jar.',
        ]);

        // A staple the cook makes from this recipe, a pint at a time: the jar in the fridge is
        // empty, so it's on the restock list to make.
        $onions = Ingredient::query()->named('Pickled red onions')->firstOrFail();

        $onions->update([
            'is_core' => true,
            'made_from_recipe_id' => $recipe->id,
            'batch' => '1 pint',
        ]);

        $onions->inventoryItems()->firstOrCreate(['location' => Location::Fridge], ['quantity' => 'out']);
    }

    /**
     * A few past shops at two stores, so prices show on the shopping list and ingredients, and
     * the recipes and meals can say about what their missing ingredients cost. Some things were
     * never bought with a price (masa harina, jalapeños), so an estimate names them instead.
     */
    private function purchaseHistory(): void
    {
        if (Purchase::query()->exists()) {
            return;
        }

        $costco = Store::firstOrCreate(['name' => 'Costco'], ['notes' => 'Rice, butter and olive oil in bulk.']);
        $traderJoes = Store::firstOrCreate(['name' => 'Trader Joe\'s']);

        // [store, days ago, [[name, quantity, price]]]
        $shops = [
            [$costco, 38, [['Jasmine rice', '10 lb', 18.99], ['Butter', '8 sticks', 9.49], ['Olive oil', '2 l', 21.99], ['Chicken thighs', '4.2 lb', 14.66]]],
            [$traderJoes, 24, [['Black beans', '2 cans', 1.98], ['Corn tortillas', '12', 2.49], ['Limes', '4', 1.96], ['Tomatoes', '2 lb', 3.98], ['Yellow onions', '3 lb', 2.99], ['Carrots', '2 lb', 1.99], ['Potatoes', '5 lb', 4.49], ['Bacon', '12 oz', 5.99], ['Beef broth', '1 quart', 2.99], ['Sugar', '4 lb', 3.29]]],
            [$traderJoes, 17, [['Peanut butter', '1 jar', 3.49], ['Milk', '1 gallon', 4.29], ['Eggs', '12', 3.99], ['Coconut milk', '2 cans', 3.58], ['Gochujang', '1 jar', 4.49]]],
            [$traderJoes, 5, [['Milk', '1 gallon', 4.49], ['Eggs', '12', 4.29], ['Garlic', '3 heads', 1.99], ['Fresh basil', 'a bunch', 2.49]]],
        ];

        foreach ($shops as [$store, $daysAgo, $lines]) {
            $purchase = $store->purchases()->create(['purchased_on' => today()->subDays($daysAgo)]);

            foreach ($lines as [$name, $quantity, $price]) {
                $purchase->items()->create(['name' => $name, 'quantity' => $quantity, 'price' => $price]);
            }

            $purchase->addUpMissingTotal();
        }
    }
}
