<?php

namespace App\Models;

use App\Enums\Budget;
use App\Enums\TimeToCook;
use Carbon\CarbonInterface;
use Database\Factories\HouseholdFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Who the kitchen cooks for, and how this week is. There's one, for the one kitchen: read it
 * with current() and change it with UpdateHousehold.
 *
 * `notes` is who eats here and what they like, in the cook's words ("Two of us. The kid likes
 * potatoes now and won't eat mushrooms."). The week's setting is how much room there is for
 * money (`week_budget`) and time (`week_time`) and a note about the week (`week_note`);
 * `week_set_on` is the day it was last said, so anyone reading it can tell when it's gone stale.
 * Nothing in the app sorts or hides by any of it: an assistant reads it over MCP and weighs what
 * it suggests.
 *
 * @property string|null $notes
 * @property Budget $week_budget
 * @property TimeToCook $week_time
 * @property string|null $week_note
 * @property CarbonInterface|null $week_set_on
 */
#[Fillable(['notes', 'week_budget', 'week_time', 'week_note', 'week_set_on'])]
class Household extends Model
{
    /** @use HasFactory<HouseholdFactory> */
    use HasFactory;

    /**
     * After this many days the week's setting is last week's.
     */
    public const int WEEK = 7;

    /**
     * The most the notes can run to.
     */
    public const int MAX_NOTES = 10_000;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'week_budget' => 'normal',
        'week_time' => 'normal',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'week_budget' => Budget::class,
            'week_time' => TimeToCook::class,
            'week_set_on' => 'date',
        ];
    }

    /**
     * The kitchen's household: the one saved, or a blank one that isn't saved yet.
     */
    public static function current(): self
    {
        return self::query()->oldest('id')->first() ?? new self;
    }

    /**
     * How many days ago the week's setting was said; null when it never was.
     */
    public function weekSetDaysAgo(): ?int
    {
        return $this->week_set_on === null ? null : max(0, (int) $this->week_set_on->diffInDays(today()));
    }

    /**
     * The week's setting was said more than a week ago, so it may not hold any more.
     */
    public function isWeekStale(): bool
    {
        return ($this->weekSetDaysAgo() ?? 0) > self::WEEK;
    }

    /**
     * "Keep it cheap · Keep it quick": the week in a line, leaving out what's as usual. Null
     * when the week is like any other.
     */
    public function weekLabel(): ?string
    {
        return collect([
            $this->week_budget === Budget::Normal ? null : $this->week_budget->getLabel(),
            $this->week_time === TimeToCook::Normal ? null : $this->week_time->getLabel(),
        ])->filter()->join(' · ') ?: null;
    }
}
