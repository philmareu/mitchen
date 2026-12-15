<?php

namespace App\Support;

use App\Enums\PrepKind;
use App\Enums\Sourcing;
use App\Enums\StockLevel;
use App\Enums\StorageLocation;
use App\Models\Builders\MealPlanEntryBuilder;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\MealPlanEntry;
use App\Models\RecipeIngredient;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The work planned meals need before the day they're made, as tasks with the day to do them
 * (PrepTask). For each recipe or saved meal still to be made, from the kitchen as it is now:
 *
 * - an ingredient that's only in the freezer comes out ahead (Ingredient::thawDays());
 * - one that's still ripening has to be ready in time;
 * - one that's out and homemade, hard to find or slow to ripen has to be made or bought early enough
 *   (a batch already on the plan in time covers the making);
 * - what the recipe says to do ahead (Recipe::prepAhead()).
 *
 * Plain shopping isn't a task: the entry says what it's missing (MealPlanEntry::shortfall()).
 */
final class PrepPlan
{
    /**
     * How far past the last day to look for meals whose prep falls in the days asked for.
     */
    public const int HORIZON = 30;

    /**
     * The tasks to do from one day to another, for every meal planned that needs them.
     *
     * @return Collection<int, PrepTask>
     */
    public static function between(CarbonInterface $from, CarbonInterface $to): Collection
    {
        $entries = MealPlanEntry::query()
            ->toMake()
            ->whereDate('planned_on', '<=', $to->copy()->addDays(self::HORIZON)->toDateString())
            ->withKitchen()
            ->inOrder()
            ->get();

        return self::for($entries)
            ->filter(fn (PrepTask $task): bool => ! $task->on()->isBefore($from->copy()->startOfDay()) && ! $task->on()->isAfter($to->copy()->endOfDay()))
            ->values();
    }

    /**
     * The tasks for these entries, in the order to do them.
     *
     * @param  iterable<MealPlanEntry>  $entries
     * @return Collection<int, PrepTask>
     */
    public static function for(iterable $entries): Collection
    {
        return collect($entries)
            ->flatMap(fn (MealPlanEntry $entry): Collection => self::forEntry($entry))
            ->sortBy([
                fn (PrepTask $a, PrepTask $b): int => $a->on()->toDateString() <=> $b->on()->toDateString(),
                fn (PrepTask $a, PrepTask $b): int => $a->entry->planned_on->toDateString() <=> $b->entry->planned_on->toDateString(),
                fn (PrepTask $a, PrepTask $b): int => $a->entry->meal->rank() <=> $b->entry->meal->rank(),
            ])
            ->values();
    }

    /**
     * What one planned meal needs done ahead. Nothing for words instead of a recipe, a meal
     * already made, or a day that has passed.
     *
     * @return Collection<int, PrepTask>
     */
    public static function forEntry(MealPlanEntry $entry): Collection
    {
        if (! $entry->isToMake()) {
            return collect();
        }

        $fromKitchen = $entry->lines()
            ->reject(fn (RecipeIngredient $line): bool => $line->is_optional || $line->ingredient === null || $line->ingredient->always_on_hand)
            ->map(fn (RecipeIngredient $line): ?PrepTask => self::forLine($entry, $line))
            ->filter();

        $fromRecipe = collect($entry->prepAhead())
            ->map(fn (array $step): PrepTask => new PrepTask(
                kind: PrepKind::DoAhead,
                entry: $entry,
                due: $entry->planned_on->copy()->subDays($step['days_before']),
                task: $step['task'],
                isDone: $entry->isPrepDone($step['task']),
            ));

        return $fromKitchen
            ->toBase()
            ->concat($fromRecipe)
            ->unique(fn (PrepTask $task): string => $task->key())
            ->values();
    }

    /**
     * The task of an entry by its key (PrepTask::key()), as the kitchen is now; null once it's gone.
     */
    public static function find(string $key): ?PrepTask
    {
        $entry = MealPlanEntry::query()->withKitchen()->find((int) $key);

        return $entry === null ? null : self::forEntry($entry)->first(fn (PrepTask $task): bool => $task->key() === $key);
    }

    private static function forLine(MealPlanEntry $entry, RecipeIngredient $line): ?PrepTask
    {
        /** @var Ingredient $ingredient */
        $ingredient = $line->ingredient;
        $day = fn (int $daysBefore): CarbonInterface => $entry->planned_on->copy()->subDays($daysBefore);

        if (! $line->availability()->isMissing()) {
            $frozen = self::onlyFrozen($ingredient);

            return $frozen === null || $ingredient->thawDays() === null ? null : new PrepTask(
                kind: PrepKind::Thaw,
                entry: $entry,
                due: $day($ingredient->thawDays()),
                task: "Take {$line->name} out of the freezer",
                detail: $frozen->map(fn (InventoryItem $item): string => $item->quantity->format() ?: 'Some')->join(', ').' in the freezer',
                ingredient: $ingredient,
            );
        }

        if ($line->isCoveredBySubstitute()) {
            return null;
        }

        if (($readyOn = $line->readyOn()) !== null) {
            return new PrepTask(
                kind: PrepKind::Ripen,
                entry: $entry,
                due: $readyOn,
                task: "{$line->name} should be ready",
                detail: $line->whereItIs(),
                ingredient: $ingredient,
                problem: $readyOn->isAfter($entry->planned_on) ? 'Not ready until '.$readyOn->format('D, M j') : null,
            );
        }

        $onList = $line->isOnShoppingList() ? 'on the shopping list' : null;
        $detail = fn (?string ...$parts): ?string => ucfirst(collect($parts)->filter()->join(', ')) ?: null;

        return match (true) {
            $ingredient->isHomemade() => self::making($entry, $line, $ingredient),
            $ingredient->sourcing === Sourcing::HardToFind => new PrepTask(
                kind: PrepKind::Buy,
                entry: $entry,
                due: $day($ingredient->lead_days ?? 0),
                task: "Get {$line->name}",
                detail: $detail($ingredient->leadTime(), $onList),
                ingredient: $ingredient,
            ),
            ! $ingredient->isInSeason($entry->planned_on) => new PrepTask(
                kind: PrepKind::Buy,
                entry: $entry,
                due: $day(0),
                task: "Find {$line->name}",
                detail: $detail($onList),
                ingredient: $ingredient,
                problem: 'Out of season ('.$ingredient->leadTime().')',
            ),
            (int) $ingredient->ripen_days > 0 => new PrepTask(
                kind: PrepKind::Buy,
                entry: $entry,
                due: $day($ingredient->ripen_days),
                task: "Buy {$line->name}",
                detail: $detail('takes about '.Ingredient::formatDays($ingredient->ripen_days).' to ripen', $onList),
                ingredient: $ingredient,
            ),
            default => null,
        };
    }

    /**
     * Making a batch of something homemade the meal is out of, early enough to be ready: on the
     * day, or `lead_days` before when it has to sit. A batch already planned in time is the task
     * (it shows on its own day), so there's none here; one planned too late is a problem.
     */
    private static function making(MealPlanEntry $entry, RecipeIngredient $line, Ingredient $ingredient): ?PrepTask
    {
        $sits = (int) $ingredient->lead_days;
        $batch = self::plannedBatch($entry, $ingredient);
        $ready = $batch?->planned_on->copy()->addDays($sits);

        if ($ready !== null && ! $ready->isAfter($entry->planned_on)) {
            return null;
        }

        $missing = $ingredient->makingShortfall()?->describe();

        return new PrepTask(
            kind: PrepKind::Make,
            entry: $entry,
            due: $entry->planned_on->copy()->subDays($sits),
            task: "Make {$line->name}",
            detail: ucfirst(collect([
                $sits > 0 ? 'takes about '.Ingredient::formatDays($sits) : null,
                filled($missing) ? 'needs '.$missing : null,
            ])->filter()->join(', ')) ?: null,
            ingredient: $ingredient,
            problem: $batch === null ? null : 'The batch planned for '.$batch->planned_on->format('D, M j').' won\'t be ready until '.$ready->format('D, M j'),
        );
    }

    /**
     * The first batch of a homemade ingredient on the plan, still to be made, on or before a
     * meal's day: its recipe, made the way that makes this ingredient.
     */
    private static function plannedBatch(MealPlanEntry $entry, Ingredient $ingredient): ?MealPlanEntry
    {
        if ($ingredient->made_from_recipe_id === null) {
            return null;
        }

        return MealPlanEntry::query()
            ->toMake()
            ->where('recipe_id', $ingredient->made_from_recipe_id)
            ->when($entry->exists, fn (MealPlanEntryBuilder $query) => $query->whereKeyNot($entry->getKey()))
            ->whereDate('planned_on', '<=', $entry->planned_on->toDateString())
            ->with('recipe.variants', 'recipe.makes')
            ->inOrder()
            ->get()
            ->first(fn (MealPlanEntry $batch): bool => (bool) $batch->recipe?->makesAs($batch->recipeVariant())?->is($ingredient));
    }

    /**
     * What's on hand of it when all of that is in the freezer, what's to be used first leading;
     * null when some is somewhere else (or there's none).
     *
     * @return Collection<int, InventoryItem>|null
     */
    public static function onlyFrozen(Ingredient $ingredient): ?Collection
    {
        $onHand = $ingredient->inventoryItems
            ->reject(fn (InventoryItem $item): bool => $item->quantity->level === StockLevel::Out || $item->isRipening())
            ->toBase();

        return $onHand->isNotEmpty() && $onHand->every(fn (InventoryItem $item): bool => $item->location === StorageLocation::Freezer)
            ? $onHand->sortBy(fn (InventoryItem $item): array => [$item->expires_on === null, $item->expires_on?->toDateString(), $item->id])->values()
            : null;
    }
}
