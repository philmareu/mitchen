<?php

namespace App\Mcp\Tools;

use App\Enums\Sourcing;
use App\Mcp\Tools\Concerns\PresentsKitchen;
use App\Models\Ingredient;
use App\Models\Recipe;
use App\Support\Names;
use App\Support\Quantity;
use App\Support\UnreadableQuantity;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description(<<<'TEXT'
    Change how a catalog ingredient is kept stocked or planned for, when the cook asks ("keep 10 lb of pinto beans on hand", "tell me when the rice is down to a pound", "the turkey takes three days to thaw"). Only what you pass changes.

    thaw_days and ripen_days are for the meal plan's prep tasks (get-meal-plan): how far ahead it comes out of the freezer, and how long it takes to ripen once bought.

    core makes it a staple the cook always keeps, which goes on the restock list when it runs down. restock_point is when it goes on that list. stock_target is how much to stock up to: the restock list and the shopping list then say how much to buy to be back at it. Both are for core ingredients only.

    homemade is for something the cook makes instead of buying (pickled onions, salsa, tortillas): it's never put on the shopping list for them, and the restock list says to make it. recipe_id (and variant, when one variant of the recipe is this ingredient: hot salsa) is the recipe it's made from, which makes it homemade; batch is how much a batch makes, and ready_days how long a batch sits before it's ready. Logging a cook of that recipe with how much it made (log-cook, made) puts the batch in the inventory.
    TEXT)]
#[IsIdempotent]
class UpdateIngredient extends Tool
{
    use PresentsKitchen;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'ingredient' => ['required', 'string', 'max:255'],
            'core' => ['nullable', 'boolean'],
            'restock_point' => ['nullable', 'string', 'max:255'],
            'stock_target' => ['nullable', 'string', 'max:255'],
            'thaw_days' => ['nullable', 'integer', 'min:0', 'max:14'],
            'ripen_days' => ['nullable', 'integer', 'min:0', 'max:30'],
            'homemade' => ['nullable', 'boolean'],
            'recipe_id' => ['nullable', 'integer'],
            'variant' => ['nullable', 'string', 'max:255'],
            'batch' => ['nullable', 'string', 'max:255'],
            'ready_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);

        $name = trim($validated['ingredient']);
        $ingredient = Ingredient::query()->named($name)->with(['inventoryItems', 'madeFrom.variants'])->first();

        if ($ingredient === null) {
            $close = Names::close($name, Ingredient::query()->orderBy('name')->pluck('name'));

            return Response::error("\"{$name}\" isn't in the catalog. ".($close === [] ? 'list-inventory lists what is.' : 'It has '.implode(', ', $close).'.'));
        }

        $newPoint = $validated['restock_point'] ?? null;
        $newTarget = $validated['stock_target'] ?? null;
        $isCore = isset($validated['core']) ? (bool) $validated['core'] : $ingredient->is_core;

        if (! $isCore && (filled($newPoint) || filled($newTarget))) {
            return Response::error("{$ingredient->name} isn't a core ingredient, so it's never on the restock list. Pass core: true to make it one. Nothing was saved.");
        }

        // Naming its recipe is saying the cook makes it.
        $isHomemade = isset($validated['homemade']) ? (bool) $validated['homemade'] : $ingredient->isHomemade() || isset($validated['recipe_id']);
        $recipe = isset($validated['recipe_id']) ? Recipe::query()->with('variants')->find($validated['recipe_id']) : $ingredient->madeFrom;
        // A recipe named without a variant is the recipe as written.
        $variant = filled($validated['variant'] ?? null) ? trim($validated['variant']) : (isset($validated['recipe_id']) ? null : $ingredient->made_from_variant);

        if (! $isHomemade && array_filter(Arr::only($validated, ['recipe_id', 'variant', 'batch', 'ready_days']), fn (mixed $value): bool => $value !== null) !== []) {
            return Response::error("{$ingredient->name} isn't homemade, so it has no recipe, batch or days until it's ready. Pass homemade: true to make it so. Nothing was saved.");
        }

        if (isset($validated['recipe_id']) && $recipe === null) {
            return Response::error("Recipe {$validated['recipe_id']} was not found. what-to-cook lists them all. Nothing was saved.");
        }

        if ($recipe === null && $variant !== null) {
            return Response::error("{$ingredient->name} has no recipe to be a variant of. Pass recipe_id with the variant. Nothing was saved.");
        }

        if ($isHomemade && $recipe !== null && ($problem = Ingredient::madeFromProblem($recipe, $variant, $ingredient))) {
            return Response::error("{$problem} Nothing was saved.");
        }

        try {
            $point = filled($newPoint) ? Quantity::parse($newPoint) : $ingredient->restock_point;
            $target = filled($newTarget) ? Quantity::parse($newTarget) : $ingredient->stock_target;
            $batch = filled($validated['batch'] ?? null) ? Quantity::parse($validated['batch']) : $ingredient->batch;
        } catch (UnreadableQuantity $exception) {
            return Response::error($exception->getMessage().' Nothing was saved.');
        }

        if ($problem = Ingredient::restockPointProblem($point)) {
            return Response::error("Restock point \"{$point->format()}\": {$problem} Nothing was saved.");
        }

        if ($problem = Ingredient::stockTargetProblem($target, $point)) {
            return Response::error("Stock target \"{$target->format()}\": {$problem} Nothing was saved.");
        }

        if ($problem = Ingredient::batchProblem($batch)) {
            return Response::error("Batch \"{$batch->format()}\": {$problem} Nothing was saved.");
        }

        $ingredient->update([
            'is_core' => $isCore,
            'restock_point' => $point,
            'stock_target' => $target,
            ...Arr::only($validated, array_filter(['thaw_days', 'ripen_days'], fn (string $key): bool => isset($validated[$key]))),
            ...$this->making($ingredient, $isHomemade, $recipe, $variant, $batch, $validated['ready_days'] ?? null),
        ]);

        $ingredient->unsetRelation('madeFrom');

        return Response::structured([
            'ingredient' => $this->presentIngredient($ingredient),
        ]);
    }

    /**
     * What changes about how it's made: homemade or not (bought at any store again when it
     * stops being), and for a homemade one its recipe, batch and days until it's ready. A day
     * count from when it was hard to find doesn't carry over.
     *
     * @return array<string, mixed>
     */
    private function making(Ingredient $ingredient, bool $isHomemade, ?Recipe $recipe, ?string $variant, Quantity $batch, ?int $readyDays): array
    {
        if (! $isHomemade) {
            return $ingredient->isHomemade() ? ['sourcing' => Sourcing::Grocery] : [];
        }

        return [
            'sourcing' => Sourcing::Homemade,
            'made_from_recipe_id' => $recipe?->id,
            'made_from_variant' => $variant,
            'batch' => $batch,
            'lead_days' => ($readyDays ?? ($ingredient->isHomemade() ? $ingredient->lead_days : null)) ?: null,
        ];
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'ingredient' => $schema->string()
                ->description('The catalog name, from list-inventory.')
                ->required(),
            'core' => $schema->boolean()
                ->description('true for a staple the cook always keeps, false for a one-off.'),
            'restock_point' => $schema->string()
                ->description('When it goes on the restock list: an amount ("2 lb", "1 can", "1/4 jar") or a level ("about half", "low", "out"). "low" is what it is when none is set: low or out.'),
            'stock_target' => $schema->string()
                ->description('How much to stock up to, as an amount: "10 lb", "4 cans", "a dozen". "none" takes the target off.'),
            'thaw_days' => $schema->integer()
                ->min(0)
                ->max(14)
                ->description('How many days before a planned meal it comes out of the freezer (a whole turkey: 3). 0 when it\'s cooked from frozen. Unset, meat and seafood come out a day ahead and nothing else does.'),
            'ripen_days' => $schema->integer()
                ->min(0)
                ->max(30)
                ->description('How many days it takes to ripen once bought (avocados: 3), so the meal plan says when to buy it by. 0 for none.'),
            'homemade' => $schema->boolean()
                ->description('true when the cook makes it instead of buying it, false when they buy it again (which takes its recipe and batch off).'),
            'recipe_id' => $schema->integer()
                ->description('The recipe it\'s made from, by id from what-to-cook or get-recipe. Makes it homemade. A recipe made one way is the recipe for one ingredient.'),
            'variant' => $schema->string()
                ->description('The variant of that recipe that makes this ingredient, by name ("Hot" for hot salsa). Leave out for the recipe as written.'),
            'batch' => $schema->string()
                ->description('How much a batch makes, as an amount: "1 pint", "2 jars", "a dozen". "none" takes it off.'),
            'ready_days' => $schema->integer()
                ->min(0)
                ->max(365)
                ->description('How many days a batch sits before it\'s ready (quick pickles: 3). 0 when it\'s ready as soon as it\'s made.'),
        ];
    }
}
