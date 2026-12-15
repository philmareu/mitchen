<?php

namespace App\Filament\Pages;

use App\Actions\UpdateHousehold;
use App\Enums\Budget;
use App\Enums\TimeToCook;
use App\Models\Household;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

/**
 * Who the kitchen cooks for and how this week is: the household's notes (who eats here, what
 * they like) and the week's setting (room for money and time, and a note). An assistant reads
 * it over MCP before it suggests what to cook; nothing in the app sorts or hides by it.
 */
class HouseholdPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?string $navigationLabel = 'Household';

    protected static ?string $title = 'Household';

    protected static ?string $slug = 'household';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.pages.household';

    public function getSubheading(): string
    {
        return 'Your assistant reads this before it suggests what to cook or plans meals.';
    }

    /**
     * @return array{household: Household}
     */
    protected function getViewData(): array
    {
        return ['household' => Household::current()];
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->thisWeekAction(),
            $this->notesAction(),
        ];
    }

    /**
     * How this week is. Saving it, changed or not, makes today the day it was said.
     */
    public function thisWeekAction(): Action
    {
        return Action::make('thisWeek')
            ->label('Set this week')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->modalHeading('This week')
            ->modalDescription('It changes what your assistant suggests, not what Mitchen\'s own lists show.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (): array => Household::current()->only(['week_budget', 'week_time', 'week_note']))
            ->schema([
                Radio::make('week_budget')
                    ->label('Money')
                    ->options(Budget::class)
                    ->required(),
                Radio::make('week_time')
                    ->label('Time')
                    ->options(TimeToCook::class)
                    ->required(),
                Textarea::make('week_note')
                    ->label('Anything else about this week')
                    ->rows(3)
                    ->maxLength(2_000)
                    ->placeholder('Friends over on Saturday. Out on Thursday.'),
            ])
            ->action(function (array $data, UpdateHousehold $update): void {
                $household = $update->handle([
                    'week_budget' => $data['week_budget'],
                    'week_time' => $data['week_time'],
                    'week_note' => $data['week_note'] ?? null,
                ]);

                Notification::make()
                    ->title('This week is set')
                    ->body($household->weekLabel() ?? 'A week like any other.')
                    ->success()
                    ->send();
            });
    }

    /**
     * Who eats here and what they like, in the cook's words.
     */
    public function notesAction(): Action
    {
        return Action::make('notes')
            ->label('Edit notes')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalHeading('Who eats here')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (): array => Household::current()->only(['notes']))
            ->schema([
                Textarea::make('notes')
                    ->hiddenLabel()
                    ->rows(10)
                    ->maxLength(Household::MAX_NOTES)
                    ->placeholder("Two of us: me and my 9-year-old.\nShe likes potatoes now and won't eat mushrooms.\nWe cook from scratch most nights. Fridays are pizza.")
                    ->helperText('Who you cook for, what they like and won\'t eat, how you like to cook. Your assistant can add to these as you tell it things.'),
            ])
            ->action(function (array $data, UpdateHousehold $update): void {
                $update->handle(['notes' => $data['notes'] ?? null]);

                Notification::make()
                    ->title('Notes saved')
                    ->success()
                    ->send();
            });
    }
}
