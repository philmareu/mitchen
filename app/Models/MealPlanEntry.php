<?php

namespace App\Models;

use App\Enums\Meal;
use App\Models\Builders\MealPlanEntryBuilder;
use App\Support\RecipeShortfall;
use Database\Factories\MealPlanEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something planned for a meal on a day: a recipe (made as one of its variants, scaled) or
 * just words ("Leftovers", "Out for pizza"). A meal can have several (tacos, rice and a salsa),
 * and a day's meal with none is simply open: the plan is an outline, not a schedule.
 *
 * A recipe's entry knows what it's missing (shortfall()) and is what the prep tasks are for
 * (PrepPlan). The recipe's ahead-of-time tasks done for it are kept in `prep_done`, as written.
 * Once the recipe is logged as made on its day, the entry points at that cook log.
 *
 * @property list<string>|null $prep_done
 */
#[Fillable(['planned_on', 'meal', 'recipe_id', 'name', 'variant', 'scale', 'note', 'sort'])]
#[UseEloquentBuilder(MealPlanEntryBuilder::class)]
class MealPlanEntry extends Model
{
    /** @use HasFactory<MealPlanEntryFactory> */
    use HasFactory;

    /**
     * What to eager load to say what its recipe is missing and what to do ahead.
     *
     * @var list<string>
     */
    public const array KITCHEN = [
        'recipe.ingredients.ingredient.inventoryItems',
        'recipe.ingredients.ingredient.shoppingListItems',
        'recipe.substitutes.ingredients.ingredient.inventoryItems',
        'recipe.variants.ingredients.ingredient.inventoryItems',
        'recipe.variants.ingredients.ingredient.shoppingListItems',
        'recipe.equipment',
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
            if ($entry->recipe_id === null) {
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
     * The cook log entry from making it.
     *
     * @return BelongsTo<CookLog, $this>
     */
    public function cookLog(): BelongsTo
    {
        return $this->belongsTo(CookLog::class);
    }

    /**
     * The recipe's name, or the words typed instead of one.
     */
    public function title(): string
    {
        return $this->recipe->name ?? (string) $this->name;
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
        return $this->cook_log_id !== null;
    }

    /**
     * It was made: point at the cook log entry.
     */
    public function markMade(CookLog $log): void
    {
        $this->cookLog()->associate($log)->save();
    }

    /**
     * A recipe still to be made, today or later: what prep tasks and shopping are worked out for.
     */
    public function isToMake(): bool
    {
        return $this->recipe !== null && ! $this->isMade() && ! $this->planned_on->isBefore(today());
    }

    /**
     * The recipe's ingredient lines, made the planned way. Empty without a recipe.
     *
     * @return Collection<int, RecipeIngredient>
     */
    public function lines(): Collection
    {
        return $this->recipe?->linesFor($this->recipeVariant()) ?? new Collection;
    }

    /**
     * What the recipe needs that the kitchen hasn't got, made the planned way; null without a recipe.
     */
    public function shortfall(): ?RecipeShortfall
    {
        return $this->recipe?->shortfall($this->recipeVariant());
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
