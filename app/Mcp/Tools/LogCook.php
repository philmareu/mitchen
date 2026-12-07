<?php

namespace App\Mcp\Tools;

use App\Actions\PutAwayBatch;
use App\Enums\StorageLocation;
use App\Mcp\Tools\Concerns\PresentsKitchen;
use App\Models\CookLog;
use App\Models\Recipe;
use App\Models\RecipeVariant;
use App\Support\Quantity;
use App\Support\UnreadableQuantity;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Add to a recipe\'s cook log once the cook has made it ("Made it"): when (today unless they say), which variant, how it turned out (thoughts) and what to change next time (next_time). Next-time notes wait on the recipe until the cook works them into a new version. To add to an earlier entry, such as thoughts once the pickles have sat a few days, pass its cook_log_id from get-recipe; only the fields you pass change. When the recipe is what a homemade ingredient is made from (makes in the result, and in get-recipe), ask how much it made and pass it as made: the batch goes into the inventory where that ingredient is kept (or location), not ready until ready_on when it has to sit (worked out from the ingredient when you leave it out).')]
class LogCook extends Tool
{
    use PresentsKitchen;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request, PutAwayBatch $putAway): Response|ResponseFactory
    {
        $validated = $request->validate([
            'recipe_id' => ['required', 'integer'],
            'cook_log_id' => ['nullable', 'integer'],
            'cooked_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'variant' => ['nullable', 'string', 'max:255'],
            'thoughts' => ['nullable', 'string', 'max:5000'],
            'next_time' => ['nullable', 'string', 'max:5000'],
            'made' => ['nullable', 'string', 'max:255'],
            'location' => ['nullable', Rule::enum(StorageLocation::class)],
            'ready_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $recipe = Recipe::query()->with(['variants', 'makes.inventoryItems'])->find($validated['recipe_id']);

        if ($recipe === null) {
            return Response::error("Recipe {$validated['recipe_id']} was not found. what-to-cook lists them all.");
        }

        $entry = Arr::only($validated, ['cooked_on', 'variant', 'thoughts', 'next_time']);

        if (filled($entry['variant'] ?? null)) {
            $variant = $recipe->variants->first(fn (RecipeVariant $variant): bool => mb_strtolower($variant->name) === mb_strtolower(trim($entry['variant'])));

            if ($variant === null) {
                return Response::error($recipe->variants->isEmpty()
                    ? "{$recipe->name} has no variants."
                    : "{$recipe->name} has these variants: ".$recipe->variants->pluck('name')->join(', ').'.');
            }

            $entry['variant'] = $variant->name;
        }

        $log = isset($validated['cook_log_id']) ? $recipe->cookLogs()->find($validated['cook_log_id']) : null;

        if (isset($validated['cook_log_id']) && $log === null) {
            return Response::error("{$recipe->name} has no cook log entry {$validated['cook_log_id']}.");
        }

        // The homemade ingredient a batch made this way is, if the recipe is one's.
        $madeAs = $entry['variant'] ?? $log?->variant;
        $ingredient = $recipe->makesAs($recipe->variants->first(fn (RecipeVariant $variant): bool => $variant->name === $madeAs));
        $made = null;

        if (filled($validated['made'] ?? null)) {
            if ($ingredient === null) {
                return Response::error("{$recipe->name} isn't the recipe a homemade ingredient is made from, so there's no batch to put away. Set that with update-ingredient (recipe_id), or record what was made with update-kitchen. Nothing was saved.");
            }

            try {
                $made = Quantity::parse($validated['made']);
            } catch (UnreadableQuantity $exception) {
                return Response::error($exception->getMessage().' Nothing was saved.');
            }
        }

        [$log, $item] = DB::transaction(function () use ($recipe, $log, $entry, $ingredient, $made, $validated, $putAway): array {
            if ($log === null) {
                $log = $recipe->cookLogs()->create(['cooked_on' => today()->toDateString(), ...$entry]);
            } else {
                $log->update($entry);
            }

            return [$log, $made === null ? null : $putAway->handle(
                $ingredient,
                $made,
                StorageLocation::tryFrom((string) ($validated['location'] ?? '')),
                isset($validated['ready_on']) ? CarbonImmutable::parse($validated['ready_on']) : $ingredient->readyWhenMade($log->cooked_on),
            )];
        });

        return Response::structured([
            'cook_log' => [
                'id' => $log->id,
                'recipe' => $recipe->name,
                'cooked_on' => $log->cooked_on->toDateString(),
                'version' => $log->version,
                'variant' => $log->variant,
                'thoughts' => $log->thoughts,
                'next_time' => $log->next_time,
            ],
            'waiting_notes' => $recipe->waitingNotes()->map(fn (CookLog $waiting): string => $waiting->next_time)->all(),
            'makes' => $ingredient === null ? null : [
                'ingredient' => $ingredient->name,
                'batch' => $ingredient->batch->format() ?: null,
            ],
            'put_away' => $item === null ? null : $this->presentItem($item),
        ]);
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'recipe_id' => $schema->integer()
                ->description('The recipe, by id from what-to-cook or get-recipe.')
                ->required(),
            'cook_log_id' => $schema->integer()
                ->description('An earlier entry to add to, instead of making a new one.'),
            'cooked_on' => $schema->string()
                ->format('date')
                ->description('When it was made, if not today.'),
            'variant' => $schema->string()
                ->description('The variant it was made as, by name. Leave out for the recipe as written.'),
            'thoughts' => $schema->string()
                ->description('How it turned out, in the cook\'s words.'),
            'next_time' => $schema->string()
                ->description('What to change next time, in the cook\'s words: "more salt, less vinegar".'),
            'made' => $schema->string()
                ->description('For a recipe a homemade ingredient is made from: how much the batch made ("1 pint", "2 jars", "a dozen"), to put it in the inventory.'),
            'location' => $schema->string()
                ->enum(StorageLocation::class)
                ->description('Where the batch goes, when not where that ingredient is kept.'),
            'ready_on' => $schema->string()
                ->format('date')
                ->description('The day the batch is ready, when it has to sit first. Left out, it goes by how long the ingredient takes.'),
        ];
    }
}
