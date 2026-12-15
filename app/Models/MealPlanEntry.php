<?php

namespace App\Models;

use App\Enums\Meal;
use App\Models\Builders\MealPlanEntryBuilder;
use App\Support\RecipeShortfall;
use App\Support\StoreCost;
use Database\Factories\MealPlanEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something planned for a meal on a day: a recipe (made as one of its variants, scaled), a
 * saved meal (several recipes and plain ingredients had together: "Spaghetti night") or just
 * words ("Leftovers", "Out for pizza"). A meal can have several (tacos, rice and a salsa), and
 * a day's meal with none is simply open: the plan is an outline, not a schedule.
 *
 * A recipe's or saved meal's entry knows what it's missing (shortfall()) and is what the prep
 * tasks are for (PrepPlan). The recipes' ahead-of-time tasks done for it are kept in
 * `prep_done`, as written. Once the recipe is logged as made on its day, the entry points at
 * that cook log; a saved meal has no cook log of its own, so its entry keeps when it was
 * marked as made (`made_at`), and those entries are the saved meal's history.
 *
 * @property list<string>|null $prep_done
 */
#[Fillable(['planned_on', 'meal', 'recipe_id', 'saved_meal_id', 'name', 'variant', 'scale', 'note', 'sort'])]
#[UseEloquentBuilder(MealPlanEntryBuilder::class)]
class MealPlanEntry extends Model
{
    /** @use HasFactory<MealPlanEntryFactory> */
    use HasFactory;

    /**
     * What to eager load to say what its recipe or saved meal is missing and what to do ahead.
     *
     * @var list<string>
     */
    public const array KITCHEN = [
        'recipe.ingredients.ingredient.inventoryItems',
        'recipe.ingredients.ingredient.shoppingListItems',
        'recipe.ingredients.ingredient.lastPaid',
        'recipe.substitutes.ingredients.ingredient.inventoryItems',
        'recipe.variants.ingredients.ingredient.inventoryItems',
        'recipe.variants.ingredients.ingredient.shoppingListItems',
        'recipe.variants.ingredients.ingredient.lastPaid',
        'recipe.equipment',
        'savedMeal.ingredients.ingredient.inventoryItems',
        'savedMeal.ingredients.ingredient.shoppingListItems',
        'savedMeal.ingredients.ingredient.lastPaid',
        'savedMeal.recipes.recipe.ingredients.ingredient.inventoryItems',
        'savedMeal.recipes.recipe.ingredients.ingredient.shoppingListItems',
        'savedMeal.recipes.recipe.ingredients.ingredient.lastPaid',
        'savedMeal.recipes.recipe.substitutes.ingredients.ingredient.inventoryItems',
        'savedMeal.recipes.recipe.variants.ingredients.ingredient.inventoryItems',
        'savedMeal.recipes.recipe.variants.ingredients.ingredient.shoppingListItems',
        'savedMeal.recipes.recipe.variants.ingredients.ingredient.lastPaid',
        'savedMeal.recipes.recipe.equipment',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'scale' => 1,
    ];

    protected static function booted(): void
    {
        static::saving(function (MealPlanEntry $entry): void {
            // One thing at a time: whichever of the recipe and the saved meal was just set stays.
            if ($entry->recipe_id !== null && $entry->saved_meal_id !== null) {
                $entry->isDirty('recipe_id') && ! $entry->isDirty('saved_meal_id')
                    ? $entry->savedMeal()->dissociate()
                    : $entry->recipe()->dissociate();
            }

            if ($entry->recipe_id === null && $entry->saved_meal_id === null) {
                $entry->name = trim((string) $entry->name);
                $entry->variant = null;
                $entry->scale = 1;

                return;
            }

            $entry->name = null;
            $entry->variant = $entry->recipeVariant()?->name;

            if ($entry->scale <= 0) {
                $entry->scale = 1;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'planned_on' => 'date',
            'meal' => Meal::class,
            'scale' => 'float',
            'prep_done' => 'array',
            'made_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Recipe, $this>
     */
    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    /**
     * @return BelongsTo<SavedMeal, $this>
     */
    public function savedMeal(): BelongsTo
    {
        return $this->belongsTo(SavedMeal::class);
    }

    /**
     * The cook log entry from making it.
     *
     * @return BelongsTo<CookLog, $this>
     */
    public function cookLog(): BelongsTo
    {
        return $this->belongsTo(CookLog::class);
    }

    /**
     * The recipe's or saved meal's name, or the words typed instead of one.
     */
    public function title(): string
    {
        return $this->recipe->name ?? $this->savedMeal->name ?? (string) $this->name;
    }

    /**
     * The recipe's variant to make, by name (ignoring case); null for the recipe as written.
     */
    public function recipeVariant(): ?RecipeVariant
    {
        if (blank($this->variant) || $this->recipe === null) {
            return null;
        }

        return $this->recipe->variants->first(fn (RecipeVariant $variant): bool => mb_strtolower($variant->name) === mb_strtolower(trim((string) $this->variant)));
    }

    public function isMade(): bool
    {
        return $this->cook_log_id !== null || $this->made_at !== null;
    }

    /**
     * It was made: point at the cook log entry, or for a saved meal, which has none, keep when.
     */
    public function markMade(?CookLog $log = null): void
    {
        $log === null ? $this->made_at = now() : $this->cookLog()->associate($log);

        $this->save();
    }

    /**
     * A recipe or saved meal still to be made, today or later: what prep tasks and shopping
     * are worked out for.
     */
    public function isToMake(): bool
    {
        return ($this->recipe !== null || $this->savedMeal !== null) && ! $this->isMade() && ! $this->planned_on->isBefore(today());
    }

    /**
     * The ingredient lines it takes: the recipe's, made the planned way, or everything the
     * saved meal's recipes and its own lines call for. Empty for just words.
     *
     * @return Collection<int, RecipeIngredient>
     */
    public function lines(): Collection
    {
        return $this->recipe?->linesFor($this->recipeVariant()) ?? $this->savedMeal?->lines() ?? new Collection;
    }

    /**
     * What it needs that the kitchen hasn't got, made the planned way; null for just words.
     */
    public function shortfall(): ?RecipeShortfall
    {
        return $this->recipe?->shortfall($this->recipeVariant()) ?? $this->savedMeal?->shortfall();
    }

    /**
     * The missing lines to buy: the ones from the store (storeLines()) that aren't on the
     * shopping list yet.
     *
     * @return Collection<int, RecipeIngredient>
     */
    public function linesToBuy(): Collection
    {
        return $this->storeLines()
            ->reject(fn (RecipeIngredient $line): bool => $line->isOnShoppingList())
            ->values();
    }

    /**
     * The missing lines that come from the store, on the shopping list already or not: for a
     * saved meal every line, so what two of its recipes both call for adds up.
     *
     * @return Collection<int, RecipeIngredient>
     */
    public function storeLines(): Collection
    {
        return $this->savedMeal?->storeLines() ?? $this->shortfall()?->fromStore() ?? new Collection;
    }

    /**
     * About what it still takes at the store, made at its scale.
     */
    public function storeCost(): StoreCost
    {
        return StoreCost::forLines($this->storeLines(), $this->scale);
    }

    /**
     * What to do before the day, from the recipe or the saved meal's recipes, earliest first.
     *
     * @return list<array{task: string, days_before: int}>
     */
    public function prepAhead(): array
    {
        return $this->recipe?->prepAhead() ?? $this->savedMeal?->prepAhead() ?? [];
    }

    /**
     * How long the recipe or saved meal takes ("25 min hands-on · 1 hr total"); null when it
     * doesn't say, and for just words.
     */
    public function timeLabel(): ?string
    {
        return $this->recipe?->timeLabel() ?? $this->savedMeal?->timeLabel();
    }

    /**
     * The day and meal in words: "tonight's dinner", "tomorrow's lunch", "Thu dinner" in the
     * week ahead, "dinner on Wed, Dec 16" further off; just the day for something else.
     */
    public function slot(): string
    {
        $meal = $this->meal->isCore() ? mb_strtolower($this->meal->getLabel()) : null;
        $day = $this->planned_on->format('D, M j');

        return match (true) {
            $this->planned_on->isToday() => $meal === null ? 'today' : ($this->meal === Meal::Dinner ? 'tonight\'s dinner' : "today's {$meal}"),
            $this->planned_on->isTomorrow() => $meal === null ? 'tomorrow' : "tomorrow's {$meal}",
            $this->planned_on->isAfter(today()) && $this->planned_on->isBefore(today()->addDays(7)) => trim($this->planned_on->format('D').' '.$meal),
            default => $meal === null ? $day : "{$meal} on {$day}",
        };
    }

    /**
     * Whether one of the recipe's ahead-of-time tasks is done for this meal.
     */
    public function isPrepDone(string $task): bool
    {
        return in_array(mb_strtolower(trim($task)), array_map(mb_strtolower(...), $this->prep_done ?? []), true);
    }

    /**
     * Tick one of the recipe's ahead-of-time tasks off for this meal, or untick it.
     */
    public function markPrepDone(string $task, bool $done = true): void
    {
        $task = trim($task);
        $others = array_values(array_filter($this->prep_done ?? [], fn (string $existing): bool => mb_strtolower($existing) !== mb_strtolower($task)));

        $this->prep_done = ($done ? [...$others, $task] : $others) ?: null;
        $this->save();
    }
}
