<?php

use App\Actions\UpdateHousehold;
use App\Enums\Budget;
use App\Enums\TimeToCook;
use App\Models\Household;

// A Monday.
beforeEach(fn () => $this->travelTo('2026-12-07 09:00'));

it('starts as a week like any other, with nothing saved', function () {
    expect(Household::current())
        ->exists->toBeFalse()
        ->notes->toBeNull()
        ->week_budget->toBe(Budget::Normal)
        ->week_time->toBe(TimeToCook::Normal)
        ->weekSetDaysAgo()->toBeNull()
        ->isWeekStale()->toBeFalse()
        ->weekLabel()->toBeNull();
});

it('changes only what it\'s given, and keeps the one household', function () {
    $update = app(UpdateHousehold::class);

    $update->handle(['notes' => "  Two of us.\nThe kid won't eat mushrooms.  "]);
    $update->handle(['week_budget' => Budget::Tight, 'week_note' => ' Friends over Saturday. ']);
    $update->handle(['week_time' => TimeToCook::Project]);

    expect(Household::query()->count())->toBe(1)
        ->and(Household::current())
        ->notes->toBe("Two of us.\nThe kid won't eat mushrooms.")
        ->week_budget->toBe(Budget::Tight)
        ->week_time->toBe(TimeToCook::Project)
        ->week_note->toBe('Friends over Saturday.')
        ->weekLabel()->toBe('Keep it cheap · Time for a project');

    $update->handle(['notes' => ' ', 'week_note' => null]);

    expect(Household::current())
        ->notes->toBeNull()
        ->week_note->toBeNull()
        ->week_budget->toBe(Budget::Tight);
});

it('makes today the day the week was said whenever something about the week is, and not for the notes', function () {
    $update = app(UpdateHousehold::class);
    $update->handle(['week_budget' => Budget::Tight]);

    expect(Household::current()->week_set_on->toDateString())->toBe('2026-12-07');

    $this->travelTo('2026-12-12 09:00');
    $update->handle(['notes' => 'Two of us.']);

    expect(Household::current())
        ->week_set_on->toDateString()->toBe('2026-12-07')
        ->weekSetDaysAgo()->toBe(5)
        ->isWeekStale()->toBeFalse();

    $this->travelTo('2026-12-15 09:00');

    expect(Household::current())
        ->weekSetDaysAgo()->toBe(8)
        ->isWeekStale()->toBeTrue();

    // Saying the same again confirms it.
    $update->handle(['week_budget' => Budget::Tight]);

    expect(Household::current())
        ->week_set_on->toDateString()->toBe('2026-12-15')
        ->isWeekStale()->toBeFalse();
});
