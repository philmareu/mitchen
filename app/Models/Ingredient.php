<?php

namespace App\Models;

use App\Enums\IngredientCategory;
use App\Enums\Sourcing;
use App\Enums\StockLevel;
use App\Enums\StorageLocation;
use App\Enums\Unit;
use App\Models\Builders\IngredientBuilder;
use App\Support\Quantity;
use App\Support\RecipeShortfall;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\IngredientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use InvalidArgumentException;

/**
 * Something you cook with. Core ingredients are staples you always keep on hand;
 * the rest are one-offs bought for a particular recipe.
 *
 * A core ingredient goes on the restock list when what's on hand gets down to its
 * restock point ("¼ jar", "2 cans", "out"), or by default when it's low or out. Its stock target
 * ("10 lb", "4 cans") is how much to stock up to, which says how much to buy when restocking.
 *
 * Some are always on hand and never tracked, like tap water: recipes count them as there.
 * Water and ice start out that way.
 *
 * Some take planning to get more of (Sourcing): hard to find (`lead_days` to get it in) or
 * seasonal (in the stores the months in `season`).
 *
 * A homemade one is made, not bought: it's never put on the shopping list for the cook, and the
 * restock list says to make it. It can point at the recipe it's made from (`madeFrom`, and which
 * variant: hot and mild salsa are two ingredients from one recipe), say how much a `batch` makes,
 * and how many days after it's made it's ready (`lead_days`; none = right away).
 *
 * For a planned meal, `thaw_days` is how far ahead it comes out of the freezer (meat and seafood
 * a day ahead unless set; 0 for something cooked from frozen) and `ripen_days` how long it takes
 * to ripen once bought (avocados), so the plan says when to buy it by.
 *
 * @property list<int>|null $season
 */
#[Fillable(['name', 'category', 'is_core', 'always_on_hand', 'sourcing', 'lead_days', 'made_from_recipe_id', 'made_from_variant', 'batch', 'season', 'thaw_days', 'ripen_days', 'restock_point', 'stock_target', 'notes'])]
#[UseEloquentBuilder(IngredientBuilder::class)]
class Ingredient extends Model
{
    /** @use HasFactory<IngredientFactory> */
    use HasFactory;

    /**
     * Names that start out always on hand.
     */
    private const array ALWAYS_ON_HAND = ['water', 'tap water', 'ice', 'ice water'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'sourcing' => 'grocery',
    ];

    protected static function booted(): void
    {
        static::creating(function (Ingredient $ingredient): void {
            $ingredient->always_on_hand ??= in_array(mb_strtolower(trim($ingredient->name)), self::ALWAYS_ON_HAND, true);
        });

        static::saving(function (Ingredient $ingredient): void {
            if (! $ingredient->sourcing->hasLeadDays()) {
                $ingredient->lead_days = null;
            }

            if ($ingredient->sourcing !== Sourcing::Seasonal) {
                $ingredient->season = null;
            }

            if (! $ingredient->isHomemade()) {
                $ingredient->made_from_recipe_id = null;
                $ingredient->batch = null;
            }

            if ($ingredient->made_from_recipe_id === null) {
                $ingredient->made_from_variant = null;
            } elseif ($ingredient->isDirty(['made_from_recipe_id', 'made_from_variant'])) {
                // Spelled like the recipe's variant; one it hasn't got is the recipe as written.
                $ingredient->unsetRelation('madeFrom');
                $ingredient->made_from_variant = $ingredient->madeFromVariant()?->name;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'category' => IngredientCategory::class,
            'is_core' => 'boolean',
            'always_on_hand' => 'boolean',
            'sourcing' => Sourcing::class,
            'lead_days' => 'integer',
            'thaw_days' => 'integer',
            'ripen_days' => 'integer',
            'restock_amount' => 'float',
            'restock_unit' => Unit::class,
            'restock_level' => StockLevel::class,
            'target_amount' => 'float',
            'target_unit' => Unit::class,
            'batch_amount' => 'float',
            'batch_unit' => Unit::class,
        ];
    }

    /**
     * @return HasMany<InventoryItem, $this>
     */
    public function inventoryItems(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }

    /**
     * @return HasMany<ShoppingListItem, $this>
     */
    public function shoppingListItems(): HasMany
    {
        return $this->hasMany(ShoppingListItem::class);
    }

    /**
     * @return HasMany<PurchaseItem, $this>
     */
    public function purchaseItems(): HasMany
    {
        return $this->hasMany(PurchaseItem::class);
    }

    /**
     * The recipe a homemade ingredient is made from.
     *
     * @return BelongsTo<Recipe, $this>
     */
    public function madeFrom(): BelongsTo
    {
        return $this->belongsTo(Recipe::class, 'made_from_recipe_id');
    }

    /**
     * The cook makes it rather than buying it.
     */
    public function isHomemade(): bool
    {
        return $this->sourcing === Sourcing::Homemade;
    }

    /**
     * The variant of its recipe it's made as, by name (ignoring case); null for the recipe as
     * written.
     */
    public function madeFromVariant(): ?RecipeVariant
    {
        if (blank($this->made_from_variant) || $this->madeFrom === null) {
            return null;
        }

        return $this->madeFrom->variants->first(fn (RecipeVariant $variant): bool => mb_strtolower($variant->name) === mb_strtolower(trim((string) $this->made_from_variant)));
    }

    /**
     * "Fresh salsa (Hot)": the recipe it's made from, and the variant. Null without a recipe.
     */
    public function madeFromLabel(): ?string
    {
        return $this->madeFrom === null
            ? null
            : $this->madeFrom->name.(filled($this->made_from_variant) ? " ({$this->made_from_variant})" : '');
    }

    /**
     * What its recipe needs that the kitchen hasn't got, to make a batch; null without a recipe.
     */
    public function makingShortfall(): ?RecipeShortfall
    {
        return $this->madeFrom?->loadMissing(Recipe::KITCHEN)->shortfall($this->madeFromVariant());
    }

    /**
     * Why it can't be made from a recipe (as a variant), or null when it can: the variant has to
     * be one of the recipe's, and a recipe made one way is one ingredient.
     */
    public static function madeFromProblem(Recipe $recipe, ?string $variant, ?self $except = null): ?string
    {
        $variant = filled($variant) ? mb_strtolower(trim($variant)) : '';
        $made = $recipe->variants->first(fn (RecipeVariant $candidate): bool => mb_strtolower($candidate->name) === $variant);

        if ($variant !== '' && $made === null) {
            return $recipe->variants->isEmpty()
                ? "{$recipe->name} has no variants."
                : "{$recipe->name} has these variants: ".$recipe->variants->pluck('name')->join(', ').'.';
        }

        $other = $recipe->makes()
            ->when($except?->exists, fn (Builder $query) => $query->whereKeyNot($except->getKey()))
            ->get()
            ->first(fn (self $ingredient): bool => mb_strtolower((string) $ingredient->made_from_variant) === $variant);

        return $other === null
            ? null
            : $recipe->name.($made === null ? '' : " ({$made->name})")." already makes {$other->name}.";
    }

    /**
     * Why an amount can't be what a batch makes, or null when it can: like a stock target, it has
     * to say how much.
     */
    public static function batchProblem(Quantity $batch): ?string
    {
        return $batch->level !== null && $batch->level !== StockLevel::Out
            ? 'That doesn\'t say how much a batch makes. Try an amount such as "1 pint", "2 jars" or "a dozen".'
            : null;
    }

    /**
     * The day a batch made on a day (today by default) is ready, when that's still to come; null
     * when it's ready as soon as it's made.
     */
    public function readyWhenMade(?CarbonInterface $madeOn = null): ?CarbonInterface
    {
        $ready = ($madeOn ?? today())->copy()->startOfDay()->addDays($this->isHomemade() ? (int) $this->lead_days : 0);

        return $ready->isAfter(today()) ? $ready : null;
    }

    /**
     * Where new supply of it goes: where the low or out item is (it takes its place), else
     * wherever it's kept, else where things from its aisle usually go.
     */
    public function whereItGoes(): StorageLocation
    {
        $items = $this->inventoryItems->sortByDesc('updated_at');
        $item = $items->first(fn (InventoryItem $item): bool => $item->quantity->needsRestock()) ?? $items->first();

        return $item->location ?? $this->category?->usualLocation() ?? StorageLocation::Pantry;
    }

    /**
     * The most recently recorded purchase of it that has a price.
     *
     * @return HasOne<PurchaseItem, $this>
     */
    public function lastPaid(): HasOne
    {
        return $this->hasOne(PurchaseItem::class)->ofMany(['id' => 'max'], fn (Builder $query) => $query->whereNotNull('price'));
    }

    public function needsRestocking(): bool
    {
        return $this->is_core && $this->restock_point->isReachedBy(
            $this->inventoryItems->map(fn (InventoryItem $item): Quantity => $item->quantity),
        );
    }

    /**
     * How much to buy (or make) to be back at the stock target, counting what's on hand that can
     * be measured against it (Quantity::missingFrom()). Null for a one-off, without a target, or
     * when there's that much already.
     */
    public function restockAmount(): ?Quantity
    {
        if (! $this->is_core) {
            return null;
        }

        return $this->stock_target->missingFrom(
            $this->inventoryItems->map(fn (InventoryItem $item): Quantity => $item->quantity),
        );
    }

    /**
     * What restocking it takes, for the restock list: "Buy 8 lb", "Make 2 pints", "Make a batch
     * (1 pint)". Null for something bought with no stock target to say how much.
     */
    public function restockLabel(): ?string
    {
        $amount = $this->restockAmount()?->format();

        return match (true) {
            ! $this->isHomemade() => $amount === null ? null : "Buy {$amount}",
            $amount !== null => "Make {$amount}",
            default => 'Make a batch'.($this->batch->isUnknown() ? '' : " ({$this->batch->format()})"),
        };
    }

    /**
     * Why a restock point can't be used, or null when it can. "Full" would put the ingredient
     * on the restock list whenever any of it was opened.
     */
    public static function restockPointProblem(Quantity $point): ?string
    {
        return $point->level === StockLevel::Full
            ? 'That would keep it on the restock list all the time. Try "about half", an amount, or leave it blank.'
            : null;
    }

    /**
     * Why a stock target can't be used with a restock point, or null when it can. It has to be
     * an amount ("out", or none at all, is no target), and more than an amount it's restocked at.
     */
    public static function stockTargetProblem(Quantity $target, Quantity $restockPoint): ?string
    {
        if ($target->level !== null && $target->level !== StockLevel::Out) {
            return 'That doesn\'t say how much to buy. Try an amount such as "10 lb", "4 cans" or "a dozen".';
        }

        $comparable = $restockPoint->isMeasured() ? $target->amountIn($restockPoint->unit) : null;

        return $comparable !== null && $comparable <= $restockPoint->amount + 0.0001
            ? "That's no more than the restock point ({$restockPoint->format()}), so there would never be anything to buy."
            : null;
    }

    /**
     * Whether it's on the shopping list, ticked or not: a ticked entry stays until it's put away.
     * Uses the loaded relation when there is one.
     */
    public function isOnShoppingList(): bool
    {
        return $this->relationLoaded('shoppingListItems')
            ? $this->shoppingListItems->isNotEmpty()
            : $this->shoppingListItems()->exists();
    }

    /**
     * Whether getting more takes planning on the day (today by default): a hard-to-find or
     * homemade ingredient always does, a seasonal one when it's out of season.
     */
    public function needsLeadTime(?CarbonInterface $on = null): bool
    {
        return match ($this->sourcing) {
            Sourcing::Grocery => false,
            Sourcing::Seasonal => ! $this->isInSeason($on),
            default => true,
        };
    }

    /**
     * How many days before a meal it comes out of the freezer: what's set for it, else a day
     * for meat and seafood. Null when it doesn't need thawing (set to 0, or any other aisle).
     */
    public function thawDays(): ?int
    {
        $days = $this->thaw_days ?? ($this->category === IngredientCategory::MeatAndSeafood ? 1 : 0);

        return $days > 0 ? $days : null;
    }

    /**
     * Anything but a seasonal ingredient is always in season, and so is one with no months set.
     */
    public function isInSeason(?CarbonInterface $on = null): bool
    {
        return $this->sourcing !== Sourcing::Seasonal
            || blank($this->season)
            || in_array(($on ?? today())->month, $this->season, true);
    }

    /**
     * What getting more takes, for a recipe that needs it: "homemade, about 3 days", "hard to
     * find", "in season Jun–Aug". Null for a grocery-store ingredient.
     */
    public function leadTime(): ?string
    {
        return match ($this->sourcing) {
            Sourcing::Grocery => null,
            Sourcing::Seasonal => blank($this->season) ? 'seasonal' : 'in season '.self::formatMonths($this->season),
            default => mb_strtolower($this->sourcing->getLabel()).($this->lead_days ? ', about '.self::formatDays($this->lead_days) : ''),
        };
    }

    /**
     * "3 days", "a week", "3 weeks".
     */
    public static function formatDays(int $days): string
    {
        return match (true) {
            $days === 1 => 'a day',
            $days === 7 => 'a week',
            $days % 7 === 0 => ($days / 7).' weeks',
            default => $days.' days',
        };
    }

    /**
     * Months as runs, across the new year too: [6, 7, 8, 10] is "Jun–Aug, Oct", [12, 1, 2]
     * "Dec–Feb".
     *
     * @param  list<int>  $months
     */
    public static function formatMonths(array $months): string
    {
        if (count(array_unique($months)) >= 12) {
            return 'all year';
        }

        $name = fn (int $month): string => CarbonImmutable::create(2000, $month, 1)->format('M');
        $next = fn (int $month): int => $month % 12 + 1;
        $runs = [];

        foreach (collect($months)->unique()->sort() as $month) {
            if (in_array($month === 1 ? 12 : $month - 1, $months, true)) {
                continue;
            }

            $last = $month;

            while (in_array($next($last), $months, true)) {
                $last = $next($last);
            }

            $runs[] = $last === $month ? $name($month) : $name($month).'–'.$name($last);
        }

        return implode(', ', $runs);
    }

    /**
     * Months as a sorted list of numbers, whatever the form sends ("6" or 6).
     *
     * @return Attribute<list<int>|null, array<int|string>|null>
     */
    protected function season(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?array => $value === null ? null : json_decode($value, true),
            set: fn (?array $value): ?string => blank($value) ? null : json_encode(collect($value)
                ->map(fn (int|string $month): int => (int) $month)
                ->filter(fn (int $month): bool => $month >= 1 && $month <= 12)
                ->unique()
                ->sort()
                ->values()
                ->all()),
        );
    }

    /**
     * When to restock, stored like an inventory quantity. Unknown means "when it's low or out".
     *
     * @return Attribute<Quantity, Quantity|StockLevel|string|null>
     */
    protected function restockPoint(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes): Quantity => Quantity::fromStorage(
                $attributes['restock_amount'] ?? null,
                isset($attributes['restock_unit']) ? Unit::from($attributes['restock_unit']) : null,
                isset($attributes['restock_level']) ? StockLevel::from($attributes['restock_level']) : null,
            ),
            set: function (Quantity|StockLevel|string|null $value): array {
                $storage = Quantity::from($value)->toStorage();

                return [
                    'restock_amount' => $storage['amount'],
                    'restock_unit' => $storage['unit'],
                    'restock_level' => $storage['stock_level'],
                ];
            },
        );
    }

    /**
     * How much to stock up to: always an amount, in two columns. Unknown means no target, and so
     * does "out" or zero, so it's read back from the columns rather than cached as it was set.
     *
     * @return Attribute<Quantity, Quantity|string|null>
     */
    protected function stockTarget(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes): Quantity => Quantity::fromStorage(
                $attributes['target_amount'] ?? null,
                isset($attributes['target_unit']) ? Unit::from($attributes['target_unit']) : null,
                null,
            ),
            set: function (Quantity|string|null $value): array {
                $target = Quantity::from($value);

                if ($target->level !== null && $target->level !== StockLevel::Out) {
                    throw new InvalidArgumentException('A stock target has to be an amount, not a stock level.');
                }

                return [
                    'target_amount' => $target->amount,
                    'target_unit' => $target->unit?->value,
                ];
            },
        )->withoutObjectCaching();
    }

    /**
     * How much a batch of a homemade ingredient makes: always an amount, in two columns, like
     * the stock target. Unknown when the cook hasn't said.
     *
     * @return Attribute<Quantity, Quantity|string|null>
     */
    protected function batch(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes): Quantity => Quantity::fromStorage(
                $attributes['batch_amount'] ?? null,
                isset($attributes['batch_unit']) ? Unit::from($attributes['batch_unit']) : null,
                null,
            ),
            set: function (Quantity|string|null $value): array {
                $batch = Quantity::from($value);

                if ($batch->level !== null && $batch->level !== StockLevel::Out) {
                    throw new InvalidArgumentException('What a batch makes has to be an amount, not a stock level.');
                }

                return [
                    'batch_amount' => $batch->amount,
                    'batch_unit' => $batch->unit?->value,
                ];
            },
        )->withoutObjectCaching();
    }
}
