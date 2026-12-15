<?php

namespace App\Support;

use App\Models\MealPlanEntry;
use App\Models\RecipeIngredient;
use Illuminate\Support\Number;

/**
 * About what a trip to the store for some missing ingredients comes to, going by what each cost
 * the last time it was bought. It counts whole packs: a recipe that needs 3 lb of something last
 * bought as 2 lb for $10 counts two of them, and an amount that can't be compared with what was
 * bought counts one. An ingredient never bought with a price is named instead of guessed at.
 */
final readonly class StoreCost
{
    /**
     * @param  float  $known  What the ingredients with a price add up to.
     * @param  list<string>  $priced  The ingredients it counts.
     * @param  list<string>  $unpriced  The ingredients with no price yet.
     */
    public function __construct(
        public float $known = 0,
        public array $priced = [],
        public array $unpriced = [],
    ) {}

    /**
     * What these lines cost to buy, each ingredient once with its amounts added up.
     *
     * @param  iterable<RecipeIngredient>  $lines  Loaded with `ingredient.lastPaid`.
     */
    public static function forLines(iterable $lines, float $scale = 1): self
    {
        return self::forNeeds(collect($lines)->map(fn (RecipeIngredient $line): array => [$line, $scale])->all());
    }

    /**
     * What everything these planned meals have to get from the store costs: an ingredient two of
     * them need is counted once, for what they call for together.
     *
     * @param  iterable<MealPlanEntry>  $entries  Loaded with MealPlanEntry::KITCHEN.
     */
    public static function forEntries(iterable $entries): self
    {
        $needs = [];

        foreach ($entries as $entry) {
            if (! $entry->isToMake()) {
                continue;
            }

            foreach ($entry->storeLines() as $line) {
                $needs[] = [$line, $entry->scale];
            }
        }

        return self::forNeeds($needs);
    }

    /**
     * @param  list<array{RecipeIngredient, float}>  $needs  Each line with how far it's scaled.
     */
    private static function forNeeds(array $needs): self
    {
        $ingredients = [];

        foreach ($needs as [$line, $scale]) {
            $key = (string) ($line->ingredient_id ?? mb_strtolower($line->name));

            $ingredients[$key] ??= ['name' => $line->ingredient->name ?? $line->name, 'paid' => $line->ingredient?->lastPaid, 'amounts' => []];
            $ingredients[$key]['amounts'][] = $line->measuredQuantity($scale);
        }

        $known = 0.0;
        $priced = [];
        $unpriced = [];

        foreach ($ingredients as $ingredient) {
            $paid = $ingredient['paid'];

            if ($paid?->price === null) {
                $unpriced[] = $ingredient['name'];

                continue;
            }

            $known += (float) $paid->price * self::packs($ingredient['amounts'], $paid->quantity);
            $priced[] = $ingredient['name'];
        }

        return new self(round($known, 2), $priced, $unpriced);
    }

    /**
     * How many of what was bought last time it takes to have these amounts: one, unless they
     * add up to more than it in a unit that converts.
     *
     * @param  list<Quantity|null>  $amounts
     */
    private static function packs(array $amounts, Quantity $bought): int
    {
        if (! $bought->isMeasured() || $bought->amount <= 0) {
            return 1;
        }

        $needed = 0.0;

        foreach ($amounts as $amount) {
            $inBoughtUnit = $amount?->amountIn($bought->unit);

            if ($inBoughtUnit === null) {
                return 1;
            }

            $needed += $inBoughtUnit;
        }

        return max(1, (int) ceil($needed / $bought->amount - 1e-9));
    }

    /**
     * Nothing to get from the store.
     */
    public function isNothing(): bool
    {
        return $this->priced === [] && $this->unpriced === [];
    }

    /**
     * The total of what has a price; null when nothing does.
     */
    public function amount(): ?float
    {
        return $this->priced === [] ? null : $this->known;
    }

    /**
     * As an assistant gets it: the estimate in dollars (null when nothing has a price) and the
     * ingredients it leaves out. Null when there's nothing to buy.
     *
     * @return array{about: float|null, no_price_for: list<string>}|null
     */
    public function toArray(): ?array
    {
        return $this->isNothing() ? null : ['about' => $this->amount(), 'no_price_for' => $this->unpriced];
    }

    /**
     * "About $12", or "Under $1"; "No price yet" when nothing it needs has a price. Null when
     * there's nothing to buy.
     */
    public function about(): ?string
    {
        return match (true) {
            $this->isNothing() => null,
            $this->priced === [] => 'No price yet',
            $this->known < 1 => 'Under $1',
            default => 'About '.Number::currency(round($this->known), precision: 0),
        };
    }

    /**
     * What the figure leaves out: "plus Cilantro and Limes", or "plus 4 more with no price
     * yet". Null when it leaves nothing out, or has no figure.
     */
    public function plus(): ?string
    {
        return match (true) {
            $this->priced === [] || $this->unpriced === [] => null,
            count($this->unpriced) <= 2 => 'plus '.collect($this->unpriced)->join(' and '),
            default => 'plus '.count($this->unpriced).' with no price yet',
        };
    }

    /**
     * Both in a line: "About $12, plus Cilantro and Limes". Null when there's nothing to buy.
     */
    public function label(): ?string
    {
        return implode(', ', array_filter([$this->about(), $this->plus()])) ?: null;
    }
}
