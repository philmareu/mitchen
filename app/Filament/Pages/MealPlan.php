<?php

namespace App\Filament\Pages;

use App\Actions\AddToShoppingList;
use App\Actions\FinishPrepTask;
use App\Actions\LogMeal;
use App\Actions\PlanMeal;
use App\Enums\Meal;
use App\Enums\Readiness;
use App\Filament\Resources\Recipes\Pages\ViewRecipe;
use App\Filament\Resources\Recipes\RelationManagers\CookLogsRelationManager;
use App\Filament\Resources\SavedMeals\SavedMealResource;
use App\Models\Ingredient;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use App\Models\RecipeVariant;
use App\Models\SavedMeal;
use App\Support\PrepPlan;
use App\Support\PrepTask;
use App\Support\StoreCost;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Livewire\Attributes\Url;

/**
 * The meal plan: a week of days, each with its breakfast, lunch and dinner, filled or open,
 * and what to do that day ahead of the meals coming up (PrepPlan): take something out of the
 * freezer, buy the avocados, brine the chicken. It's an outline: an open meal is fine, and
 * "Leftovers" is as good an entry as a recipe.
 */
class MealPlan extends Page
{
    /**
     * How many days the page shows.
     */
    public const int DAYS = 7;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?string $navigationLabel = 'Meal plan';

    protected static ?string $title = 'Meal plan';

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.meal-plan';

    /**
     * The first day shown (YYYY-MM-DD); today when it's not set.
     */
    #[Url]
    public ?string $from = null;

    /**
     * What's planned for the days shown, loaded once for a render.
     *
     * @var Collection<int, MealPlanEntry>|null
     */
    private ?Collection $shown = null;

    public function firstDay(): CarbonImmutable
    {
        try {
            return filled($this->from) ? CarbonImmutable::createFromFormat('!Y-m-d', $this->from) : CarbonImmutable::today();
        } catch (InvalidFormatException) {
            return CarbonImmutable::today();
        }
    }

    public function lastDay(): CarbonImmutable
    {
        return $this->firstDay()->addDays(self::DAYS - 1);
    }

    /**
     * The days shown, and about what their meals still take at the store.
     */
    public function getSubheading(): string
    {
        $cost = StoreCost::forEntries($this->entries())->label();

        return $this->firstDay()->format('D, M j').' – '.$this->lastDay()->format('D, M j')
            .($cost === null ? '' : ' · At the store: '.lcfirst($cost));
    }

    /**
     * "Today", "Tomorrow", "Wed" within the week ahead, else "Wed, Dec 16".
     */
    public static function dayLabel(CarbonInterface $day): string
    {
        return match (true) {
            $day->isToday() => 'Today',
            $day->isTomorrow() => 'Tomorrow',
            $day->isYesterday() => 'Yesterday',
            $day->isAfter(today()) && $day->isBefore(today()->addDays(7)) => $day->format('D'),
            default => $day->format('D, M j'),
        };
    }

    /**
     * "Planned for Thu dinner", with what there is to do ahead and a link to the plan: for
     * planning from a recipe's or a meal's own page.
     */
    public static function plannedNotification(MealPlanEntry $entry): Notification
    {
        $ahead = PrepPlan::forEntry($entry->load(MealPlanEntry::KITCHEN));

        return Notification::make()
            ->title(e('Planned for '.$entry->slot()))
            ->body(e($ahead->isEmpty()
                ? 'Nothing to do ahead.'
                : 'Ahead: '.$ahead->map(fn (PrepTask $task): string => $task->task.' ('.mb_strtolower(self::dayLabel($task->on())).')')->join('; ').'.'))
            ->actions([
                Action::make('open')
                    ->label('Open the meal plan')
                    ->url(self::getUrl()),
            ])
            ->success();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        // An action may have changed the plan since it was last loaded.
        $this->shown = null;

        $entries = $this->entries();
        $tasks = PrepPlan::between($this->firstDay(), $this->lastDay());

        return [
            'meals' => Meal::core(),
            'days' => collect(range(0, self::DAYS - 1))
                ->map(fn (int $offset): CarbonImmutable => $this->firstDay()->addDays($offset))
                ->map(fn (CarbonImmutable $day): array => [
                    'date' => $day,
                    'entries' => $entries
                        ->filter(fn (MealPlanEntry $entry): bool => $entry->planned_on->isSameDay($day))
                        ->groupBy(fn (MealPlanEntry $entry): string => $entry->meal->value),
                    'tasks' => $tasks->filter(fn (PrepTask $task): bool => $task->on()->isSameDay($day))->values(),
                ]),
        ];
    }

    /**
     * What's planned for the days shown.
     *
     * @return Collection<int, MealPlanEntry>
     */
    private function entries(): Collection
    {
        return $this->shown ??= MealPlanEntry::query()
            ->between($this->firstDay(), $this->lastDay())
            ->withKitchen()
            ->inOrder()
            ->get();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('earlier')
                ->label('Earlier')
                ->icon(Heroicon::OutlinedChevronLeft)
                ->iconButton()
                ->color('gray')
                ->action(fn () => $this->show($this->firstDay()->subDays(self::DAYS))),
            Action::make('today')
                ->label('Today')
                ->color('gray')
                ->visible(fn (): bool => ! $this->firstDay()->isToday())
                ->action(fn () => $this->show(CarbonImmutable::today())),
            Action::make('later')
                ->label('Later')
                ->icon(Heroicon::OutlinedChevronRight)
                ->iconButton()
                ->color('gray')
                ->action(fn () => $this->show($this->firstDay()->addDays(self::DAYS))),
            $this->addToShoppingListAction(),
            $this->planning(Action::make('planMeal'))
                ->label('Plan a meal')
                ->icon(Heroicon::OutlinedPlus),
        ];
    }

    private function show(CarbonImmutable $day): void
    {
        $this->from = $day->isToday() ? null : $day->toDateString();
    }

    /**
     * Plan something for a day's meal: the view passes the day and meal of the slot, and for a
     * batch of something homemade, the ingredient it makes.
     */
    public function planAction(): Action
    {
        return $this->planning(Action::make('plan'));
    }

    private function planning(Action $action): Action
    {
        return $action
            ->modalHeading('Plan a meal')
            ->modalDescription('One of your meals, a recipe, or just words: leftovers, out for pizza. Leaving a meal open is fine too.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Add to the plan')
            ->fillForm(function (array $arguments): array {
                // A batch of something homemade, from its "Make" task: its recipe, made that way.
                $makes = is_numeric($arguments['makes'] ?? null) ? Ingredient::query()->find((int) $arguments['makes']) : null;

                return [
                    'planned_on' => $this->day($arguments['date'] ?? null)->toDateString(),
                    'meal' => (Meal::tryFrom((string) ($arguments['meal'] ?? '')) ?? Meal::Dinner)->value,
                    'recipe_id' => $makes?->made_from_recipe_id,
                    'variant' => $makes?->madeFromVariant()?->name,
                    'scale' => '1',
                ];
            })
            ->schema($this->entryFields())
            ->action(function (array $data, PlanMeal $plan): void {
                $entry = $plan->handle(
                    CarbonImmutable::parse($data['planned_on']),
                    self::meal($data['meal']),
                    match (true) {
                        filled($data['saved_meal_id'] ?? null) => SavedMeal::query()->findOrFail($data['saved_meal_id']),
                        filled($data['recipe_id'] ?? null) => Recipe::query()->findOrFail($data['recipe_id']),
                        default => trim((string) $data['name']),
                    },
                    $data['variant'] ?? null,
                    (float) ($data['scale'] ?? 1),
                    $data['note'] ?? null,
                );

                Notification::make()
                    ->title(e('Planned '.$entry->title().' for '.$entry->slot()))
                    ->success()
                    ->send();
            });
    }

    /**
     * Change a planned meal, move it to another day or meal, or take it off the plan.
     */
    public function editEntryAction(): Action
    {
        return Action::make('editEntry')
            ->modalHeading(fn (array $arguments): string => $this->entry($arguments)?->title() ?? 'Planned meal')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (array $arguments): array => ($entry = $this->entry($arguments)) === null ? [] : [
                'planned_on' => $entry->planned_on->toDateString(),
                'meal' => $entry->meal->value,
                'saved_meal_id' => $entry->saved_meal_id,
                'recipe_id' => $entry->recipe_id,
                'name' => $entry->name,
                'variant' => $entry->recipeVariant()?->name,
                'scale' => (string) $entry->scale,
                'note' => $entry->note,
            ])
            ->schema($this->entryFields())
            ->extraModalFooterActions([
                Action::make('remove')
                    ->label('Take off the plan')
                    ->color('danger')
                    ->action(function (Action $parentAction): void {
                        $this->entry($parentAction->getArguments())?->delete();

                        Notification::make()
                            ->title('Taken off the plan')
                            ->success()
                            ->send();
                    })
                    ->cancelParentActions(),
            ])
            ->action(function (array $arguments, array $data, PlanMeal $plan): void {
                $entry = $this->entry($arguments);

                if ($entry === null) {
                    return;
                }

                $plan->change($entry, [
                    'planned_on' => CarbonImmutable::parse($data['planned_on']),
                    'meal' => self::meal($data['meal']),
                    'saved_meal_id' => filled($data['saved_meal_id'] ?? null) ? (int) $data['saved_meal_id'] : null,
                    'recipe_id' => filled($data['recipe_id'] ?? null) ? (int) $data['recipe_id'] : null,
                    'name' => $data['name'] ?? null,
                    'variant' => $data['variant'] ?? null,
                    'scale' => (float) ($data['scale'] ?? 1),
                    'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
                ]);

                Notification::make()
                    ->title('Saved')
                    ->success()
                    ->send();
            });
    }

    /**
     * "Made it" for a planned recipe: adds to its cook log, which marks the entry as made. For
     * a saved meal, the entry is marked and the recipes ticked go in their cook logs (LogMeal).
     */
    public function madeItAction(): Action
    {
        return Action::make('madeIt')
            ->modalHeading(fn (array $arguments): string => 'Made '.($this->entry($arguments)?->title() ?? 'it'))
            ->modalDescription(fn (array $arguments): string => $this->entry($arguments)?->savedMeal === null
                ? 'How did it turn out? You can add your thoughts later from the recipe\'s cook log.'
                : 'The rotation goes by when you last had it.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel(fn (array $arguments): string => $this->entry($arguments)?->savedMeal === null ? 'Add to the cook log' : 'Mark as made')
            ->schema(fn (array $arguments): array => match (true) {
                ($entry = $this->entry($arguments)) === null => [],
                $entry->savedMeal !== null => SavedMealResource::madeFields($entry->savedMeal),
                $entry->recipe !== null => CookLogsRelationManager::madeItFields($entry->recipe, $entry->scale),
                default => [],
            })
            ->fillForm(fn (array $arguments): array => match (true) {
                ($entry = $this->entry($arguments)) === null => [],
                $entry->savedMeal !== null => SavedMealResource::madeDefaults($entry->savedMeal),
                $entry->recipe !== null => [
                    'cooked_on' => ($madeOn = $entry->planned_on->isAfter(today()) ? today() : $entry->planned_on)->toDateString(),
                    'variant' => $entry->recipeVariant()?->name,
                    ...CookLogsRelationManager::batchDefaults($entry->recipe, $entry->recipeVariant()?->name, $entry->scale, $madeOn->toDateString()),
                ],
                default => [],
            })
            ->action(function (array $arguments, array $data, LogMeal $logMeal): void {
                $entry = $this->entry($arguments);

                if ($entry?->savedMeal !== null && ! $entry->isMade()) {
                    $logMeal->handle($entry->savedMeal, $entry->planned_on, SavedMealResource::recipesMade($data), $entry);

                    Notification::make()
                        ->title(e('Marked '.$entry->title().' as made'))
                        ->success()
                        ->send();

                    return;
                }

                if ($entry?->recipe === null || $entry->isMade()) {
                    return;
                }

                $log = $entry->recipe->cookLogs()->create(CookLogsRelationManager::logData($data));
                $putAway = CookLogsRelationManager::putBatchAway($entry->recipe, $data);

                // Logging it marks the entry planned for that day as made; made on another day, this one is.
                if (! $entry->refresh()->isMade()) {
                    MealPlanEntry::query()->where('cook_log_id', $log->id)->update(['cook_log_id' => null]);
                    $entry->markMade($log);
                }

                Notification::make()
                    ->title('Added to the cook log')
                    ->body($putAway === null ? null : e($putAway))
                    ->success()
                    ->send();

                if ($putAway !== null) {
                    $this->dispatch('inventory-updated');
                }
            });
    }

    /**
     * Tick a prep task off: what was frozen moves to the fridge, what was ripening is ready,
     * one of the recipe's own tasks is remembered.
     */
    public function finishTaskAction(): Action
    {
        return Action::make('finishTask')
            ->action(function (array $arguments, FinishPrepTask $finish): void {
                $task = PrepPlan::find((string) ($arguments['task'] ?? ''));
                $done = $task === null ? null : $finish->handle($task);

                if ($done !== null) {
                    Notification::make()->title(e($done))->success()->send();
                    $this->dispatch('inventory-updated');
                }
            });
    }

    /**
     * Untick one of the recipe's own tasks.
     */
    public function undoTaskAction(): Action
    {
        return Action::make('undoTask')
            ->action(function (array $arguments, FinishPrepTask $finish): void {
                $task = PrepPlan::find((string) ($arguments['task'] ?? ''));

                if ($task !== null) {
                    $finish->undo($task);
                }
            });
    }

    /**
     * Everything the meals on the days shown are missing that isn't on the shopping list yet.
     */
    private function addToShoppingListAction(): Action
    {
        $needs = fn (): BaseCollection => app(AddToShoppingList::class)->planNeeds($this->entries());

        return Action::make('addToShoppingList')
            ->label('Add to shopping list')
            ->icon(Heroicon::OutlinedShoppingCart)
            ->color('gray')
            ->disabled(fn (): bool => $needs()->isEmpty())
            ->tooltip(fn (): ?string => $needs()->isEmpty() ? 'Nothing these meals need is missing, or it\'s on the list already' : null)
            ->modalHeading('Add to the shopping list')
            ->modalDescription('What the meals planned for these days are missing and isn\'t on the list yet. What you make yourself or is still ripening is left to the prep tasks.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Add to list')
            ->fillForm(fn (): array => ['needs' => $needs()->keys()->map(fn (int|string $key): string => (string) $key)->all()])
            ->schema([
                CheckboxList::make('needs')
                    ->hiddenLabel()
                    ->options(fn (): array => $needs()->mapWithKeys(fn (array $need): array => [$need['key'] => $need['name']])->all())
                    ->descriptions(fn (): array => $needs()->mapWithKeys(fn (array $need): array => [
                        $need['key'] => collect([$need['quantity'], 'for '.implode(', ', $need['for'])])->filter()->join(' · '),
                    ])->all())
                    ->required(),
            ])
            ->action(function (array $data, AddToShoppingList $add): void {
                $added = $add->fromPlan($this->entries(), array_map(strval(...), $data['needs']));

                Notification::make()
                    ->title('Added to the shopping list')
                    ->body(e(implode(', ', $added)))
                    ->success()
                    ->send();
            });
    }

    /**
     * The fields of a planned meal, for adding and changing one.
     *
     * @return list<Component>
     */
    private function entryFields(): array
    {
        return [
            DatePicker::make('planned_on')
                ->label('Day')
                ->required()
                ->live(),
            ToggleButtons::make('meal')
                ->options(Meal::class)
                ->inline()
                ->required(),
            Select::make('saved_meal_id')
                ->label('Meal')
                ->options(fn (): array => self::mealOptions())
                ->searchable()
                ->live()
                ->visible(fn (Get $get): bool => blank($get('recipe_id')) && SavedMeal::query()->exists())
                ->belowContent(fn (Get $get): ?string => self::workFor(SavedMeal::query()->withKitchen()->find($get('saved_meal_id')), null, $get('planned_on'))),
            Select::make('recipe_id')
                ->label(fn (): string => SavedMeal::query()->exists() ? 'Or a recipe' : 'Recipe')
                ->options(fn (): array => self::recipeOptions())
                ->searchable()
                ->live()
                ->afterStateUpdated(fn (Set $set) => $set('variant', null))
                ->requiredWithoutAll(['name', 'saved_meal_id'])
                ->validationMessages(['required_without_all' => 'Pick a meal or a recipe, or say what it is below.'])
                ->hidden(fn (Get $get): bool => filled($get('saved_meal_id')))
                ->belowContent(fn (Get $get): ?string => self::workFor(
                    Recipe::query()->with([...Recipe::KITCHEN, ...Recipe::PRICES, 'ingredients.ingredient.shoppingListItems', 'variants.ingredients.ingredient.shoppingListItems'])->find($get('recipe_id')),
                    $get('variant'),
                    $get('planned_on'),
                )),
            TextInput::make('name')
                ->label('Or just say what')
                ->placeholder('Leftovers, out for pizza, wing it')
                ->maxLength(255)
                ->hidden(fn (Get $get): bool => filled($get('recipe_id')) || filled($get('saved_meal_id'))),
            Select::make('variant')
                ->options(fn (Get $get): array => self::variants($get('recipe_id')))
                ->placeholder('As written')
                ->live()
                ->visible(fn (Get $get): bool => self::variants($get('recipe_id')) !== []),
            Select::make('scale')
                ->label('How much')
                ->options(fn (Get $get): array => self::scaleOptions($get('recipe_id'), $get('scale')))
                ->selectablePlaceholder(false)
                ->visible(fn (Get $get): bool => filled($get('recipe_id')) || filled($get('saved_meal_id'))),
            Textarea::make('note')
                ->rows(2)
                ->maxLength(1_000)
                ->placeholder('Use up the rice from Monday.'),
        ];
    }

    /**
     * Every recipe, grouped by how close the kitchen is to making it, closest first.
     *
     * @return array<string, array<int, string>>
     */
    private static function recipeOptions(): array
    {
        return Recipe::query()
            ->with(Recipe::KITCHEN)
            ->orderBy('name')
            ->get()
            ->groupBy(fn (Recipe $recipe): int => $recipe->closestShortfall()->readiness()->rank())
            ->sortKeys()
            ->mapWithKeys(fn (Collection $recipes, int $rank): array => [
                Readiness::cases()[$rank]->getLabel() => $recipes->pluck('name', 'id')->all(),
            ])
            ->all();
    }

    /**
     * The cook's meals: the rotation first, the one had longest ago leading, then the rest.
     *
     * @return array<string, array<int, string>>
     */
    private static function mealOptions(): array
    {
        return SavedMeal::query()
            ->withLastHad()
            ->orderByDesc('in_rotation')
            ->longestSinceHad()
            ->get()
            ->groupBy(fn (SavedMeal $meal): string => $meal->in_rotation ? 'Your rotation' : 'Other meals')
            ->map(fn (Collection $meals): array => $meals
                ->mapWithKeys(fn (SavedMeal $meal): array => [$meal->id => $meal->name.' · '.(($lastHad = $meal->lastHadOn()) === null ? 'not had yet' : 'last had '.$lastHad->format('M j'))])
                ->all())
            ->all();
    }

    /**
     * What picking this recipe or meal for that day takes: what's missing, how long it takes,
     * about what it costs at the store and what to do ahead.
     */
    private static function workFor(Recipe|SavedMeal|null $what, mixed $variant, mixed $plannedOn): ?string
    {
        if ($what === null) {
            return null;
        }

        $entry = (new MealPlanEntry([
            'planned_on' => filled($plannedOn) ? (string) $plannedOn : today()->toDateString(),
            'variant' => filled($variant) ? (string) $variant : null,
        ]))
            ->setRelation('recipe', $what instanceof Recipe ? $what : null)
            ->setRelation('savedMeal', $what instanceof SavedMeal ? $what : null);

        $shortfall = $entry->shortfall();

        if ($shortfall === null) {
            return null;
        }

        $tasks = PrepPlan::forEntry($entry);

        return collect([
            $shortfall->readiness()->getLabel().($shortfall->describe() === '' ? '.' : ': '.$shortfall->describe().'.'),
            ($time = $entry->timeLabel()) === null ? null : ucfirst($time).'.',
            ($cost = $entry->storeCost()->label()) === null ? null : 'At the store: '.lcfirst($cost).'.',
            $tasks->isEmpty()
                ? 'Nothing to do ahead.'
                : 'Ahead: '.$tasks->map(fn (PrepTask $task): string => $task->task.' ('.mb_strtolower(self::dayLabel($task->on())).')')->join('; ').'.',
        ])->filter()->join(' ');
    }

    /**
     * @return array<string, string>
     */
    private static function variants(mixed $recipeId): array
    {
        return blank($recipeId) ? [] : RecipeVariant::query()
            ->where('recipe_id', $recipeId)
            ->orderBy('sort')
            ->orderBy('id')
            ->pluck('name', 'name')
            ->all();
    }

    /**
     * The recipe page's scales, with what each serves or makes, plus the entry's own when an
     * assistant set another.
     *
     * @return array<string, string>
     */
    private static function scaleOptions(mixed $recipeId, mixed $current): array
    {
        $servings = blank($recipeId) ? null : Recipe::query()->whereKey($recipeId)->value('servings');

        return collect(ViewRecipe::SCALES)
            ->when(is_numeric($current) && (float) $current > 0, fn (BaseCollection $scales) => $scales->push((string) (float) $current))
            ->unique()
            ->sortBy(fn (string $scale): float => (float) $scale)
            ->mapWithKeys(function (string $scale) use ($servings): array {
                $scaled = $servings === null ? null : $servings * (float) $scale;

                return [$scale => ViewRecipe::formatScale((float) $scale).($scaled === null ? '' : ' · '.(floor($scaled) == $scaled ? (int) $scaled : round($scaled, 1)))];
            })
            ->all();
    }

    /**
     * The planned meal an action is for.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function entry(array $arguments): ?MealPlanEntry
    {
        $id = $arguments['entry'] ?? null;

        return is_numeric($id) ? MealPlanEntry::query()->withKitchen()->find((int) $id) : null;
    }

    /**
     * The day a new entry starts on: the one asked for, else today when it's showing, else the
     * first day shown.
     */
    private function day(mixed $date): CarbonImmutable
    {
        try {
            if (filled($date)) {
                return CarbonImmutable::createFromFormat('!Y-m-d', (string) $date);
            }
        } catch (InvalidFormatException) {
            // Falls through to the default.
        }

        $today = CarbonImmutable::today();

        return $today->isBetween($this->firstDay(), $this->lastDay()) ? $today : $this->firstDay();
    }

    private static function meal(mixed $state): Meal
    {
        return $state instanceof Meal ? $state : (Meal::tryFrom((string) $state) ?? Meal::Dinner);
    }
}
