<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * How the cook gets more of an ingredient. Anything but a grocery-store one takes planning
 * when it's out: a special trip or an order, waiting for its season, or making a batch.
 *
 * A homemade one is made from a recipe instead of bought (pickled onions, salsa, tortillas), so
 * nothing puts it on the shopping list for the cook: the restock list says to make it.
 */
enum Sourcing: string implements HasDescription, HasLabel
{
    case Grocery = 'grocery';
    case HardToFind = 'hard_to_find';
    case Seasonal = 'seasonal';
    case Homemade = 'homemade';

    public function getLabel(): string
    {
        return match ($this) {
            self::Grocery => 'Any grocery store',
            self::HardToFind => 'Hard to find',
            self::Seasonal => 'Seasonal',
            self::Homemade => 'Homemade',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Grocery => 'Whenever you shop.',
            self::HardToFind => 'A special trip or an order online.',
            self::Seasonal => 'Only in the stores some months of the year.',
            self::Homemade => 'You make it from a recipe instead of buying it: pickles, salsa, tortillas.',
        };
    }

    /**
     * Whether it can take days to get, or to be ready once it's made, which the cook can say.
     */
    public function hasLeadDays(): bool
    {
        return in_array($this, [self::HardToFind, self::Homemade], true);
    }
}
