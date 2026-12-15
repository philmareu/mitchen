<?php

namespace App\Models;

use App\Enums\Availability;
use App\Enums\Course;
use App\Enums\Diet;
use App\Enums\Protein;
use App\Models\Builders\RecipeBuilder;
use App\Models\Concerns\OwnsPhotos;
use App\Support\Minutes;
use App\Support\RecipeShortfall;
use Database\Factories\RecipeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A recipe the cook keeps: their own, one they've tweaked, or one off a package. Its
 * ingredients point at the catalog and its equipment at the kitchen's equipment, so it can
 * say what's on hand. The photos are the original card or page, kept privately.
 *
 * Cuisine, course, main protein, diets and tags describe it for sorting and finding it. Like
 * the name, source and notes they aren't versioned. A cuisine or tag takes the spelling of one
 * already in use, ignoring case, so "mexican" and "Mexican" stay one cuisine.
 *
 * `prep_ahead` is what has to be started before the day it's made (brine the chicken the day
 * before, start the slow cooker that morning): the meal plan turns it into tasks on the right days.
 *
 * `hands_on_minutes` is how long it keeps the cook busy and `total_minutes` how long from
 * starting to the table, as the card says them. They describe it too, and aren't versioned.
 *
 * @property array<int|string, mixed>|null $prep_ahead
 */
#[Fillable(['name', 'source', 'cuisine', 'course', 'protein', 'diets', 'tags', 'servings', 'hands_on_minutes', 'total_minutes', 'steps', 'prep_ahead', 'notes', 'photos'])]
#[UseEloquentBuilder(RecipeBuilder::class)]
class Recipe extends Model
{
    /** @use HasFactory<RecipeFactory> */
    use HasFactory;

    use OwnsPhotos;

    /**
     * Where photos are stored on the disk.
     */
    public const string PHOTO_DIRECTORY = 'recipes';

    /**
     * The furthest ahead one of its tasks can be.
     */
    public const int MAX_DAYS_BEFORE = 60;

    /**
     * The longest a time can be: a week, for something that cures or ferments.
     */
    public const int MAX_MINUTES = 10_080;

    /**
     * What to eager load to say what's on hand for it.
     *
     * @var list<string>
     */
    public const array KITCHEN = [
        'ingredients.ingredient.inventoryItems',
        'substitutes.ingredients.ingredient.inventoryItems',
        'variants.ingredients.ingredient.inventoryItems',
        'equipment',
    ];

    /**
     * What to eager load, with KITCHEN, to say what the missing ingredients cost at the store
     * (RecipeShortfall::storeCost()).
     *
     * @var list<string>
     */
    public const array PRICES = [
        'ingredients.ingredient.lastPaid',
        'variants.ingredients.ingredient.lastPaid',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'version' => 1,
    ];

    protected static function booted(): void
    {
        static::saving(function (Recipe $recipe): void {
            $others = fn (): RecipeBuilder => Recipe::query()->when($recipe->exists, fn (RecipeBuilder $query) => $query->whereKeyNot($recipe->getKey()));

            if ($recipe->isDirty('cuisine')) {
                $cuisine = trim((string) $recipe->cuisine);

                $recipe->cuisine = $cuisine === ''
                    ? null
                    : self::spelledAsInUse($cuisine, $others()->cuisines());
            }

            if ($recipe->isDirty('tags')) {
                $inUse = $others()->tagsInUse();

                $recipe->tags = collect($recipe->tags ?? [])
                    ->map(fn (mixed $tag): string => trim((string) $tag))
                    ->filter()
                    ->map(fn (string $tag): string => self::spelledAsInUse($tag, $inUse))
                    ->unique(fn (string $tag): string => mb_strtolower($tag))
                    ->values()
                    ->all();
            }

            if ($recipe->isDirty('diets')) {
                $diets = collect($recipe->diets ?? [])->map(fn (mixed $diet): ?Diet => $diet instanceof Diet ? $diet : Diet::tryFrom((string) $diet));

                $recipe->diets = collect(Diet::cases())
                    ->filter(fn (Diet $diet): bool => $diets->contains($diet))
                    ->map(fn (Diet $diet): string => $diet->value)
                    ->values()
                    ->all();
            }

            if ($recipe->isDirty('prep_ahead')) {
                $recipe->prep_ahead = $recipe->prepAhead() ?: null;
            }
        });
    }

    /**
     * What to do before the day it's made, earliest first: each a task and how many days before
     * (0 for earlier that day).
     *
     * @return list<array{task: string, days_before: int}>
     */
    public function prepAhead(): array
    {
        return collect($this->prep_ahead ?? [])
            ->filter(fn (mixed $step): bool => is_array($step) && filled($step['task'] ?? null))
            ->map(fn (array $step): array => [
                'task' => trim((string) $step['task']),
                'days_before' => min(max(0, (int) ($step['days_before'] ?? 0)), self::MAX_DAYS_BEFORE),
            ])
            ->sortByDesc('days_before')
            ->values()
            ->all();
    }

    /**
     * "Earlier that day", "The day before", "3 days before".
     */
    public static function daysBeforeLabel(int $days): string
    {
        return match (true) {
            $days <= 0 => 'Earlier that day',
            $days === 1 => 'The day before',
            default => $days.' days before',
        };
    }

    /**
     * @param  iterable<string>  $inUse
     */
    private static function spelledAsInUse(string $name, iterable $inUse): string
    {
        foreach ($inUse as $existing) {
            if (mb_strtolower($existing) === mb_strtolower($name)) {
                return $existing;
            }
        }

        return $name;
    }

    /**
     * The diets it meets.
     *
     * @return list<Diet>
     */
    public function dietList(): array
    {
        return collect($this->diets ?? [])
            ->map(fn (mixed $diet): ?Diet => Diet::tryFrom((string) $diet))
            ->filter()
            ->values()
            ->all();
    }

    protected function casts(): array
    {
        return [
            'course' => Course::class,
            'protein' => Protein::class,
            'diets' => 'array',
            'tags' => 'array',
            'servings' => 'integer',
            'hands_on_minutes' => 'integer',
            'total_minutes' => 'integer',
            'steps' => 'array',
            'prep_ahead' => 'array',
            'photos' => 'array',
            'version' => 'integer',
        ];
    }

    /**
     * "25 min hands-on · 1 hr 10 min total"; null when the recipe doesn't say.
     */
    public function timeLabel(): ?string
    {
        return Minutes::describe($this->hands_on_minutes, $this->total_minutes);
    }

    /**
     * The same as a line and what goes under it, for a table.
     *
     * @return array{string|null, string|null}
     */
    public function timeLines(): array
    {
        return Minutes::lines($this->hands_on_minutes, $this->total_minutes);
    }

    /**
     * Its own ingredient lines (not those of its substitutes or variants).
     *
     * @return HasMany<RecipeIngredient, $this>
     */
    public function ingredients(): HasMany
    {
        return $this->hasMany(RecipeIngredient::class)
            ->whereNull('substitute_id')
            ->whereNull('variant_id')
            ->orderBy('sort')
            ->orderBy('id')
            ->chaperone();
    }

    /**
     * @return HasMany<RecipeSubstitute, $this>
     */
    public function substitutes(): HasMany
    {
        return $this->hasMany(RecipeSubstitute::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * @return HasMany<RecipeEquipment, $this>
     */
    public function equipment(): HasMany
    {
        return $this->hasMany(RecipeEquipment::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * @return HasMany<RecipeVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(RecipeVariant::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * The homemade ingredients it's the recipe for: the jar a batch goes into.
     *
     * @return HasMany<Ingredient, $this>
     */
    public function makes(): HasMany
    {
        return $this->hasMany(Ingredient::class, 'made_from_recipe_id')->orderBy('name');
    }

    /**
     * The homemade ingredient a batch made this way is: the one made from that variant, else the
     * one made from the recipe as written (a salsa without cilantro is still the salsa). Null
     * when it isn't the recipe for any.
     */
    public function makesAs(?RecipeVariant $variant = null): ?Ingredient
    {
        $made = fn (?string $as): ?Ingredient => $this->makes->first(fn (Ingredient $ingredient): bool => mb_strtolower((string) $ingredient->made_from_variant) === mb_strtolower((string) $as));

        return ($variant === null ? null : $made($variant->name)) ?? $made(null);
    }

    /**
     * The ingredient lines for making it as a variant: the variant's line for an ingredient
     * replaces the recipe's (and drops it when it's left out), its other lines are added at the
     * end. The recipe's own lines without one.
     *
     * @return Collection<int, RecipeIngredient>
     */
    public function linesFor(?RecipeVariant $variant): Collection
    {
        if ($variant === null) {
            return $this->ingredients;
        }

        $changes = $variant->ingredients->each(fn (RecipeIngredient $line) => $line->setRelation('recipe', $this));
        $ownIngredients = $this->ingredients->pluck('ingredient_id');

        return $this->ingredients
            ->map(fn (RecipeIngredient $line): RecipeIngredient => $changes->firstWhere('ingredient_id', $line->ingredient_id) ?? $line)
            ->concat($changes->reject(fn (RecipeIngredient $line): bool => $ownIngredients->contains($line->ingredient_id)))
            ->reject(fn (RecipeIngredient $line): bool => $line->is_left_out)
            ->values();
    }

    /**
     * Earlier versions, newest first.
     *
     * @return HasMany<RecipeVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(RecipeVersion::class)->orderByDesc('number');
    }

    /**
     * Each time the cook made it, latest first.
     *
     * @return HasMany<CookLog, $this>
     */
    public function cookLogs(): HasMany
    {
        return $this->hasMany(CookLog::class)->orderByDesc('cooked_on')->orderByDesc('id');
    }

    /**
     * Notes for next time that no version has taken in yet, oldest first.
     *
     * @return Collection<int, CookLog>
     */
    public function waitingNotes(): Collection
    {
        return $this->cookLogs()
            ->whereNotNull('next_time')
            ->whereNull('used_in_version')
            ->reorder('cooked_on')
            ->orderBy('id')
            ->get();
    }

    /**
     * What a version is made of, to keep when it changes and to compare: servings, ingredient
     * lines, substitutes, variants, equipment, steps and what's done ahead. The name, source, notes and photos aren't versioned.
     *
     * @return array{servings: int|null, ingredients: list<array{quantity: string|null, name: string, note: string|null, is_optional: bool}>, substitutes: list<array{instead_of: string, note: string|null, ingredients: list<array{quantity: string|null, name: string}>}>, variants: list<array{name: string, notes: string|null, ingredients: list<array{quantity: string|null, name: string, is_left_out: bool}>}>, equipment: list<string>, steps: list<string>, prep_ahead: list<array{task: string, days_before: int}>}
     */
    public function snapshot(): array
    {
        $this->load(['ingredients', 'substitutes.ingredients', 'variants.ingredients', 'equipment']);

        return [
            'servings' => $this->servings,
            'ingredients' => $this->ingredients
                ->map(fn (RecipeIngredient $line): array => [
                    'quantity' => $line->quantity,
                    'name' => $line->name,
                    'note' => $line->note,
                    'is_optional' => $line->is_optional,
                ])
                ->values()
                ->all(),
            'substitutes' => $this->substitutes
                ->map(fn (RecipeSubstitute $substitute): array => [
                    'instead_of' => $substitute->instead_of,
                    'note' => $substitute->note,
                    'ingredients' => $substitute->ingredients
                        ->map(fn (RecipeIngredient $line): array => ['quantity' => $line->quantity, 'name' => $line->name])
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
            'variants' => $this->variants
                ->map(fn (RecipeVariant $variant): array => [
                    'name' => $variant->name,
                    'notes' => $variant->notes,
                    'ingredients' => $variant->ingredients
                        ->map(fn (RecipeIngredient $line): array => ['quantity' => $line->quantity, 'name' => $line->name, 'is_left_out' => $line->is_left_out])
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
            'equipment' => $this->equipment->pluck('name')->values()->all(),
            'steps' => array_values($this->steps ?? []),
            'prep_ahead' => $this->prepAhead(),
        ];
    }

    /**
     * What it needs that the kitchen doesn't have, made as written: the names of ingredients
     * that are out with no substitute on hand (optional ones aside) and equipment that isn't listed.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        return $this->shortfall()->names();
    }

    /**
     * What it needs that the kitchen doesn't have, made as written or as a variant.
     */
    public function shortfall(?RecipeVariant $variant = null): RecipeShortfall
    {
        return new RecipeShortfall(
            ingredients: $this->linesFor($variant)
                ->filter(fn (RecipeIngredient $line): bool => ! $line->is_optional && $line->availability()->isMissing() && ! $line->isCoveredBySubstitute())
                ->values(),
            equipment: $this->equipment
                ->reject(fn (RecipeEquipment $piece): bool => $piece->isInKitchen())
                ->map(fn (RecipeEquipment $piece): string => $piece->name)
                ->values()
                ->all(),
            variant: $variant,
        );
    }

    /**
     * The closest way to make it: as written, unless a variant is closer (a variant without
     * cilantro is ready to cook when the cilantro's out). Among those, the one missing least.
     */
    public function closestShortfall(): RecipeShortfall
    {
        $asWritten = $this->shortfall();

        return $this->variants
            ->map(fn (RecipeVariant $variant): RecipeShortfall => $this->shortfall($variant))
            ->filter(fn (RecipeShortfall $shortfall): bool => $shortfall->readiness()->isCloserThan($asWritten->readiness()))
            ->sortBy([
                fn (RecipeShortfall $a, RecipeShortfall $b): int => $a->readiness()->rank() <=> $b->readiness()->rank(),
                fn (RecipeShortfall $a, RecipeShortfall $b): int => $a->ingredients->count() <=> $b->ingredients->count(),
            ])
            ->first() ?? $asWritten;
    }

    /**
     * Ingredients worth getting: out or running low (not ripening: there's some coming), not
     * on the shopping list already, and not something the cook makes.
     *
     * @return Collection<int, RecipeIngredient>
     */
    public function ingredientsToBuy(?RecipeVariant $variant = null): Collection
    {
        return $this->linesFor($variant)
            ->reject(fn (RecipeIngredient $line): bool => in_array($line->availability(), [Availability::OnHand, Availability::Ripening], true)
                || $line->isOnShoppingList()
                || (bool) $line->ingredient?->isHomemade())
            ->values();
    }
}
