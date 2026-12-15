<?php

use App\Enums\Budget;
use App\Enums\TimeToCook;
use App\Filament\Pages\HouseholdPage;
use App\Models\Household;

use function Pest\Livewire\livewire;

beforeEach(function () {
    // A Monday.
    $this->travelTo('2026-12-07 09:00');

    actingAsCook();
});

it('shows a week like any other until something is said', function () {
    $this->get(HouseholdPage::getUrl())
        ->assertOk()
        ->assertSeeInOrder(['This week', 'Not set yet', 'The usual', 'Who eats here', 'Nothing yet.']);
});

it('sends guests to the login page', function () {
    auth()->logout();

    $this->get(HouseholdPage::getUrl())->assertRedirect('/login');
});

it('sets how this week is', function () {
    livewire(HouseholdPage::class)
        ->mountAction('thisWeek')
        ->assertSchemaStateSet(['week_budget' => Budget::Normal, 'week_time' => TimeToCook::Normal, 'week_note' => null])
        ->setActionData(['week_budget' => Budget::Tight, 'week_time' => TimeToCook::Busy, 'week_note' => 'Out on Thursday.'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('This week is set')
        ->assertSeeInOrder(['Set today.', 'Keep it cheap', 'Keep it quick', 'Out on Thursday.']);

    expect(Household::current())
        ->week_budget->toBe(Budget::Tight)
        ->week_time->toBe(TimeToCook::Busy)
        ->week_note->toBe('Out on Thursday.')
        ->week_set_on->toDateString()->toBe('2026-12-07');
});

it('asks whether the week\'s setting is still right once it\'s over a week old', function () {
    Household::factory()->tightAndBusy('2026-11-25')->create();

    livewire(HouseholdPage::class)
        ->assertSee('Set 12 days ago, on Wed, Nov 25. Is it still right?')
        ->mountAction('thisWeek')
        ->assertSchemaStateSet(['week_budget' => Budget::Tight, 'week_time' => TimeToCook::Busy])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertSee('Set today.');
});

it('keeps the household\'s notes, shown as text', function () {
    Household::factory()->create(['notes' => 'Two of us.']);

    livewire(HouseholdPage::class)
        ->assertSee('Two of us.')
        ->mountAction('notes')
        ->assertSchemaStateSet(['notes' => 'Two of us.'])
        ->setActionData(['notes' => "Two of us.\n<b>The kid</b> won't eat mushrooms."])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Notes saved')
        ->assertSee('<b>The kid</b>')
        ->assertDontSee('<b>The kid</b>', escape: false);

    expect(Household::query()->sole())
        ->notes->toBe("Two of us.\n<b>The kid</b> won't eat mushrooms.")
        ->week_set_on->toBeNull();
});
