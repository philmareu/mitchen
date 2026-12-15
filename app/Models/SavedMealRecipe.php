<?php

namespace App\Models;

use Database\Factories\SavedMealRecipeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of the recipes in a saved meal: the sauce in "Spaghetti night", made as a variant when
 * the meal says so. An optional one ("maybe a salad") never counts as missing.
 *
 * `variant` is the variant's name as text, like a meal plan entry's, because revising a recipe
 * replaces its variants.
 */
#[Fillable(['recipe_id', 'variant', 'is_optional', 'sort'])]
class SavedMealRecipe extends Model
{
    /** @use HasFactory<SavedMealRecipeFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(function (SavedMealRecipe $part): void {
            $part->variant = $part->recipeVariant()?->name;
        });
    }

    protected function casts(): array
    {
        return [
            'is_optional' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<SavedMeal, $this>
     */
    public function savedMeal(): BelongsTo
    {
        return $this->belongsTo(SavedMeal::class);
    }

    /**
     * @return BelongsTo<Recipe, $this>
     */
    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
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

    /**
     * The recipe's ingredient lines, made the way the meal has it.
     *
     * @return Collection<int, RecipeIngredient>
     */
    public function lines(): Collection
    {
        return $this->recipe?->linesFor($this->recipeVariant()) ?? new Collection;
    }

    /**
     * "Fresh salsa (Hot)".
     */
    public function label(): string
    {
        return $this->recipe?->name.(($variant = $this->recipeVariant()) === null ? '' : " ({$variant->name})");
    }
}
