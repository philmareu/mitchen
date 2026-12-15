<?php

namespace App\Models;

use App\Enums\Meal;
use App\Models\Builders\SavedMealBuilder;
use App\Support\Minutes;
use App\Support\RecipeShortfall;
use App\Support\StoreCost;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\SavedMealFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A meal the cook has again and again, kept by name: "Spaghetti night" is the sauce recipe, the
 * meatball recipe and a box of spaghetti; "Breakfast for dinner" is bacon, eggs and toast with
 * no recipe at all. Its parts are recipes (SavedMealRecipe) and plain ingredients (its own
 * RecipeIngredient lines), and any of them can be optional ("maybe potatoes").
 *
 * The ones `in_rotation` are the regulars: the rotation is the saved meals, longest since one
 * was had first. It's planned as one entry on the meal plan, and the entries marked as made
 * are its history (`last_had_on`, from SavedMealBuilder::withLastHad()).
 *
 * @property string|null $last_had_on
 */
#[Fillable(['name', 'meal', 'in_rotation', 'hands_on_minutes', 'total_minutes', 'notes'])]
#[UseEloquentBuilder(SavedMealBuilder::class)]
class SavedMeal extends Model
{
    /** @use HasFactory<SavedMealFactory> */
    use HasFactory;

    /**
     * What to eager load to say what's on hand for it.
     *
     * @var list<string>
     */
    public const array KITCHEN = [
        'ingredients.ingredient.inventoryItems',
        'ingredients.ingredient.shoppingListItems',
        'ingredients.ingredient.lastPaid',
        'recipes.recipe.ingredients.ingredient.inventoryItems',
        'recipes.recipe.ingredients.ingredient.shoppingListItems',
        'recipes.recipe.ingredients.ingredient.lastPaid',
        'recipes.recipe.substitutes.ingredients.ingredient.inventoryItems',
        'recipes.recipe.variants.ingredients.ingredient.inventoryItems',
        'recipes.recipe.variants.ingredients.ingredient.shoppingListItems',
        'recipes.recipe.variants.ingredients.ingredient.lastPaid',
        'recipes.recipe.equipment',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'meal' => 'dinner',
        'in_rotation' => true,
    ];

    protected static function booted(): void
    {
        static::saving(function (SavedMeal $meal): void {
            $meal->name = trim($meal->name);
        });
    }

    protected function casts(): array
    {
        return [
            'meal' => Meal::class,
            'in_rotation' => 'boolean',
            'hands_on_minutes' => 'integer',
            'total_minutes' => 'integer',
        ];
    }

    /**
     * The recipes in it, in order.
     *
     * @return HasMany<SavedMealRecipe, $this>
     */
    public function recipes(): HasMany
    {
        return $this->hasMany(SavedMealRecipe::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * What it needs that no recipe covers: the spaghetti, the bacon and eggs.
     *
     * @return HasMany<RecipeIngredient, $this>
     */
    public function ingredients(): HasMany
    {
        return $this->hasMany(RecipeIngredient::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * The times it was planned.
     *
     * @return HasMany<MealPlanEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(MealPlanEntry::class);
    }

    /**
     * The recipes that are always part of it (the optional ones aside), whose recipe is still there.
     *
     * @return Collection<int, SavedMealRecipe>
     */
    public function requiredRecipes(): Collection
    {
        return $this->recipes->filter(fn (SavedMealRecipe $part): bool => ! $part->is_optional && $part->recipe !== null)->values();
    }

    /**
     * Every ingredient line it takes: those of its recipes, made the way it has them, then its
     * own. An optional recipe's lines are left out; an optional line of its own says so itself.
     *
     * @return Collection<int, RecipeIngredient>
     */
    public function lines(): Collection
    {
        $lines = new Collection;

        foreach ($this->requiredRecipes() as $part) {
            $lines = $lines->concat($part->lines());
        }

        return $lines->concat($this->ingredients)->values();
    }

    /**
     * The lines the kitchen hasn't got: out with no substitute on hand, the optional ones
     * aside. Two of its recipes can both be missing the garlic, so an ingredient can be here twice.
     *
     * @return Collection<int, RecipeIngredient>
     */
    public function missingLines(): Collection
    {
        return $this->lines()
            ->filter(fn (RecipeIngredient $line): bool => ! $line->is_optional && $line->availability()->isMissing() && ! $line->isCoveredBySubstitute())
            ->values();
    }

    /**
     * What it needs that the kitchen hasn't got, each ingredient once, and the equipment its
     * recipes call for that the kitchen doesn't have.
     */
    public function shortfall(): RecipeShortfall
    {
        return new RecipeShortfall(
            ingredients: $this->missingLines()
                ->unique(fn (RecipeIngredient $line): string => (string) ($line->ingredient_id ?? mb_strtolower($line->name)))
                ->values(),
            equipment: $this->requiredRecipes()
                ->toBase()
                ->flatMap(fn (SavedMealRecipe $part): array => $part->recipe->equipment
                    ->reject(fn (RecipeEquipment $piece): bool => $piece->isInKitchen())
                    ->map(fn (RecipeEquipment $piece): string => $piece->name)
                    ->all())
                ->unique(fn (string $name): string => mb_strtolower($name))
                ->values()
                ->all(),
        );
    }

    /**
     * The missing lines that come from the store (not what the cook makes, or what's there and
     * ripening): every line, so what two recipes both call for adds up.
     *
     * @return Collection<int, RecipeIngredient>
     */
    public function storeLines(): Collection
    {
        return $this->missingLines()
            ->reject(fn (RecipeIngredient $line): bool => $line->ingredient?->isHomemade() || $line->readyOn() !== null)
            ->values();
    }

    /**
     * About what its missing ingredients come to at the store, on the list already or not.
     */
    public function storeCost(float $scale = 1): StoreCost
    {
        return StoreCost::forLines($this->storeLines(), $scale);
    }

    /**
     * What its recipes say to do before the day, earliest first.
     *
     * @return list<array{task: string, days_before: int}>
     */
    public function prepAhead(): array
    {
        return $this->requiredRecipes()
            ->toBase()
            ->flatMap(fn (SavedMealRecipe $part): array => $part->recipe->prepAhead())
            ->unique(fn (array $step): string => mb_strtolower($step['task']))
            ->sortByDesc('days_before')
            ->values()
            ->all();
    }

    /**
     * How long it keeps the cook busy: its own time when it has one, else its recipes' added
     * up, when every one of them says.
     */
    public function handsOnMinutes(): ?int
    {
        $recipes = $this->requiredRecipes();

        if ($this->hands_on_minutes !== null || $recipes->isEmpty() || $recipes->contains(fn (SavedMealRecipe $part): bool => $part->recipe->hands_on_minutes === null)) {
            return $this->hands_on_minutes;
        }

        return (int) $recipes->sum(fn (SavedMealRecipe $part): int => (int) $part->recipe->hands_on_minutes);
    }

    /**
     * How long from starting to the table: its own time when it has one, else the longest of
     * its recipes (they cook side by side), and never less than the hands-on time.
     */
    public function totalMinutes(): ?int
    {
        if ($this->total_minutes !== null) {
            return $this->total_minutes;
        }

        $longest = $this->requiredRecipes()->max(fn (SavedMealRecipe $part): ?int => $part->recipe->total_minutes ?? $part->recipe->hands_on_minutes);

        return $longest === null ? null : max((int) $longest, (int) $this->handsOnMinutes());
    }

    /**
     * "45 min hands-on · 1 hr 10 min total"; null when nothing says.
     */
    public function timeLabel(): ?string
    {
        return Minutes::describe($this->handsOnMinutes(), $this->totalMinutes());
    }

    /**
     * The same as a line and what goes under it, for a table.
     *
     * @return array{string|null, string|null}
     */
    public function timeLines(): array
    {
        return Minutes::lines($this->handsOnMinutes(), $this->totalMinutes());
    }

    /**
     * What it's made of, unless that's just the one recipe it's named after.
     */
    public function partsLabel(): ?string
    {
        $parts = $this->describeParts();

        return $parts === '' || $parts === $this->name ? null : $parts;
    }

    /**
     * What it's made of, in a line: "Spaghetti Sauce, Simple Beef Meatballs, Spaghetti, maybe Parmesan".
     */
    public function describeParts(): string
    {
        $maybe = fn (string $name, bool $optional): string => $optional ? 'maybe '.$name : $name;

        return $this->recipes
            ->filter(fn (SavedMealRecipe $part): bool => $part->recipe !== null)
            ->toBase()
            ->map(fn (SavedMealRecipe $part): string => $maybe($part->label(), $part->is_optional))
            ->concat($this->ingredients->toBase()->map(fn (RecipeIngredient $line): string => $maybe($line->name, $line->is_optional)))
            ->join(', ');
    }

    /**
     * The last day it was had (a made entry on the plan); null when it never was. Read from
     * `last_had_on` when the query loaded it (SavedMealBuilder::withLastHad()).
     */
    public function lastHadOn(): ?CarbonInterface
    {
        $day = array_key_exists('last_had_on', $this->attributes)
            ? $this->attributes['last_had_on']
            : $this->entries()->made()->max('planned_on');

        return blank($day) ? null : CarbonImmutable::parse((string) $day)->startOfDay();
    }
}
