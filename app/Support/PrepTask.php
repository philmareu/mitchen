<?php

namespace App\Support;

use App\Enums\PrepKind;
use App\Models\Ingredient;
use App\Models\MealPlanEntry;
use Carbon\CarbonInterface;

/**
 * One thing to do ahead of a planned meal, and the day to do it: take the chicken out of the
 * freezer the day before, buy the avocados early enough to ripen, brine the pork chops.
 * Worked out from the plan and the kitchen as they are now (PrepPlan), never stored: moving
 * the chicken to the fridge is what makes its task go away.
 */
final readonly class PrepTask
{
    /**
     * @param  CarbonInterface  $due  The day to do it, which may have passed, or come after the meal (ripening too slowly).
     * @param  string|null  $detail  More about it: "2 lb · Freezer", "Takes about 3 days".
     * @param  Ingredient|null  $ingredient  What it's about; null for one of the recipe's own tasks.
     * @param  string|null  $problem  Why it won't work out as planned: "Out of season".
     */
    public function __construct(
        public PrepKind $kind,
        public MealPlanEntry $entry,
        public CarbonInterface $due,
        public string $task,
        public ?string $detail = null,
        public ?Ingredient $ingredient = null,
        public bool $isDone = false,
        public ?string $problem = null,
    ) {}

    /**
     * The day to show it on: the day it's due, but no earlier than today and no later than the meal.
     */
    public function on(): CarbonInterface
    {
        return match (true) {
            $this->due->isAfter($this->entry->planned_on) => $this->entry->planned_on->copy(),
            $this->due->isBefore(today()) => today(),
            default => $this->due->copy(),
        };
    }

    /**
     * It should have been done before today.
     */
    public function isOverdue(): bool
    {
        return ! $this->isDone && $this->due->isBefore(today());
    }

    /**
     * It can't be ready by the meal: ripe only afterwards, or out of season.
     */
    public function isTooLate(): bool
    {
        return $this->problem !== null || $this->due->isAfter($this->entry->planned_on);
    }

    /**
     * Mitchen can tick it off: the kitchen changes with it (thawed, ripe) or the entry remembers.
     * Buying and making show up in the inventory instead.
     */
    public function canBeTicked(): bool
    {
        return in_array($this->kind, [PrepKind::Thaw, PrepKind::Ripen, PrepKind::DoAhead], true);
    }

    /**
     * "Chicken tacos, Thu dinner".
     */
    public function for(): string
    {
        return $this->entry->title().', '.$this->entry->slot();
    }

    /**
     * Names it among the tasks of its entry, to find it again from the page or an assistant.
     */
    public function key(): string
    {
        return implode('-', [
            $this->entry->id,
            $this->kind->value,
            $this->ingredient->id ?? hash('crc32b', mb_strtolower($this->task)),
        ]);
    }
}
