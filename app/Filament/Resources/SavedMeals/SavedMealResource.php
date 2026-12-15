<?php

namespace App\Filament\Resources\SavedMeals;

use App\Actions\AddToShoppingList;
use App\Actions\LogMeal;
use App\Actions\PlanMeal;
use App\Enums\Meal;
use App\Enums\Readiness;
use App\Filament\Pages\MealPlan;
use App\Filament\Resources\Recipes\RecipeResource;
use App\Filament\Resources\SavedMeals\Pages\ManageSavedMeals;
use App\Models\Builders\SavedMealBuilder;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\RecipeVariant;
use App\Models\SavedMeal;
use App\Models\SavedMealRecipe;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

/**
 * The meals the cook has again and again, each a group of recipes and plain ingredients kept
 * by name. The ones in the rotation are the regulars: the list leads with the one had longest ago.
 */
class SavedMealResource extends Resource
{
    protected static ?string $model = SavedMeal::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static ?string $navigationLabel = 'Meals';

    protected static ?string $modelLabel = 'meal';

    protected static ?string $pluralModelLabel = 'meals';

    protected static ?string $slug = 'meals';

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->placeholder('Spaghetti night'),
                ToggleButtons::make('meal')
                    ->label('Usually for')
                    ->options(Meal::class)
                    ->default(Meal::Dinner->value)
                    ->inline()
                    ->required(),
                Toggle::make('in_rotation')
                    ->label('In the rotation')
                    ->helperText('One of your regulars. Turn it off to rest a meal without deleting it.')
                    ->default(true),
                Section::make('Recipes')
                    ->description('The recipes you make for it. Tick "Maybe" for one you only make sometimes.')
                    ->schema([self::recipesRepeater()])
                    ->compact(),
                Section::make('Anything else')
                    ->description('What it needs that isn\'t in a recipe: the spaghetti, the bacon and eggs. A meal can be only these.')
                    ->schema([self::ingredientsRepeater()])
                    ->compact(),
                Section::make('How long it takes')
                    ->description('Leave these blank to go by its recipes: their hands-on times added up, and the longest of their total times.')
                    ->schema(RecipeResource::minutesFields())
                    ->columns(2)
                    ->compact(),
                Textarea::make('notes')
                    ->rows(2)
                    ->maxLength(5_000)
                    ->placeholder('Garlic bread when there\'s a baguette.'),
            ])
            ->columns(1);
    }

    private static function recipesRepeater(): Repeater
    {
        return Repeater::make('recipes')
            ->hiddenLabel()
            ->relationship()
            ->orderColumn('sort')
            ->table([
                TableColumn::make('Recipe')->markAsRequired(),
                TableColumn::make('Made as')->width('11rem'),
                TableColumn::make('Maybe')->width('5rem'),
            ])
            ->compact()
            ->defaultItems(0)
            ->addActionLabel('Add a recipe')
            ->schema([
                Select::make('recipe_id')
                    ->options(fn (): array => Recipe::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('variant', null))
                    ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                Select::make('variant')
                    ->options(fn (Get $get): array => self::variants($get('recipe_id')))
                    ->placeholder('As written')
                    ->disabled(fn (Get $get): bool => self::variants($get('recipe_id')) === [])
                    ->dehydrated(),
                Checkbox::make('is_optional'),
            ]);
    }

    private static function ingredientsRepeater(): Repeater
    {
        return Repeater::make('ingredients')
            ->hiddenLabel()
            ->relationship()
            ->orderColumn('sort')
            ->table([
                TableColumn::make('Amount')->width('9rem'),
                TableColumn::make('Ingredient')->markAsRequired(),
                TableColumn::make('Maybe')->width('5rem'),
            ])
            ->compact()
            ->defaultItems(0)
            ->addActionLabel('Add an ingredient')
            ->schema([
                TextInput::make('quantity')
                    ->maxLength(100),
                RecipeResource::ingredientNameInput(),
                Checkbox::make('is_optional'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (SavedMealBuilder $query) => $query->withKitchen()->withLastHad())
            ->defaultSort(fn (SavedMealBuilder $query) => $query->orderByDesc('in_rotation')->longestSinceHad())
            ->recordAction('edit')
            ->paginated([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(50)
            ->emptyStateIcon(Heroicon::OutlinedRectangleGroup)
            ->emptyStateHeading('No meals yet')
            ->emptyStateDescription('A meal is what you have together: a couple of recipes, or just bacon, eggs and toast. The ones in your rotation come up first when you plan.')
            ->columns([
                ...self::columns(),
                ToggleColumn::make('in_rotation')
                    ->label('In the rotation'),
            ])
            ->filters([
                TernaryFilter::make('in_rotation')
                    ->label('In the rotation'),
            ])
            ->recordActions([
                self::planAction(),
                self::hadItAction(),
                self::addToShoppingListAction(),
                ActionGroup::make([
                    EditAction::make()
                        ->modalWidth(Width::ThreeExtraLarge),
                    DeleteAction::make()
                        ->modalDescription('It comes off the meal plan too, with when you last had it. Its recipes stay.'),
                ]),
            ]);
    }

    /**
     * What a meal is, what it takes and when it was last had: for this table and the
     * dashboard's rotation.
     *
     * @return list<TextColumn>
     */
    public static function columns(): array
    {
        return [
            TextColumn::make('name')
                ->label('Meal')
                ->weight('medium')
                ->searchable()
                ->description(fn (SavedMeal $record): ?string => $record->partsLabel())
                ->wrap(),
            TextColumn::make('ready')
                ->label('What it takes')
                ->state(fn (SavedMeal $record): Readiness => $record->shortfall()->readiness())
                ->badge()
                ->description(fn (SavedMeal $record): ?string => $record->shortfall()->describe() ?: null)
                ->wrap(),
            RecipeResource::timeColumn(),
            RecipeResource::storeCostColumn(),
            TextColumn::make('last_had_on')
                ->label('Last had')
                ->date('M j, Y')
                ->placeholder('Not yet'),
        ];
    }

    /**
     * Put the meal on the plan for a day.
     */
    public static function planAction(): Action
    {
        return Action::make('plan')
            ->label('Plan it')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('gray')
            ->modalHeading(fn (SavedMeal $record): string => 'Plan '.$record->name)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Add to the plan')
            ->fillForm(fn (SavedMeal $record): array => [
                'planned_on' => today()->toDateString(),
                'meal' => $record->meal->value,
            ])
            ->schema([
                DatePicker::make('planned_on')
                    ->label('Day')
                    ->required(),
                ToggleButtons::make('meal')
                    ->options(Meal::class)
                    ->inline()
                    ->required(),
                Textarea::make('note')
                    ->rows(2)
                    ->maxLength(1_000),
            ])
            ->action(function (SavedMeal $record, array $data, PlanMeal $plan): void {
                $entry = $plan->handle(
                    CarbonImmutable::parse($data['planned_on']),
                    $data['meal'] instanceof Meal ? $data['meal'] : Meal::from((string) $data['meal']),
                    $record,
                    note: $data['note'] ?? null,
                );

                MealPlan::plannedNotification($entry)->send();
            });
    }

    /**
     * The cook had it, planned or not: it goes on the plan as made, and the recipes made go
     * in their cook logs.
     */
    public static function hadItAction(): Action
    {
        return Action::make('hadIt')
            ->label('Had it')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('gray')
            ->modalHeading(fn (SavedMeal $record): string => 'Had '.$record->name)
            ->modalDescription('It goes on the meal plan as made, so the rotation knows when you last had it.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Mark as made')
            ->fillForm(fn (SavedMeal $record): array => [
                'on' => today()->toDateString(),
                ...self::madeDefaults($record),
            ])
            ->schema(fn (SavedMeal $record): array => [
                DatePicker::make('on')
                    ->label('When')
                    ->maxDate(today())
                    ->required(),
                ...self::madeFields($record),
            ])
            ->action(function (SavedMeal $record, array $data, LogMeal $log): void {
                $entry = $log->handle($record, CarbonImmutable::parse($data['on']), self::recipesMade($data))['entry'];

                Notification::make()
                    ->title(e('Marked '.$record->name.' as made for '.$entry->slot()))
                    ->success()
                    ->send();
            });
    }

    /**
     * Which of a meal's recipes were made, for marking it as made here and on the meal plan.
     *
     * @return list<CheckboxList>
     */
    public static function madeFields(SavedMeal $meal): array
    {
        $recipes = $meal->recipes->filter(fn (SavedMealRecipe $part): bool => $part->recipe !== null);

        return $recipes->isEmpty() ? [] : [
            CheckboxList::make('recipes')
                ->label('Recipes you made')
                ->options($recipes->mapWithKeys(fn (SavedMealRecipe $part): array => [(string) $part->recipe_id => $part->label()])->all())
                ->helperText('Each goes in that recipe\'s cook log, where you can add how it turned out.'),
        ];
    }

    /**
     * Every recipe but the optional ones ticked.
     *
     * @return array{recipes: list<string>}
     */
    public static function madeDefaults(SavedMeal $meal): array
    {
        return ['recipes' => $meal->requiredRecipes()->map(fn (SavedMealRecipe $part): string => (string) $part->recipe_id)->values()->all()];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    public static function recipesMade(array $data): array
    {
        return array_map(intval(...), array_values($data['recipes'] ?? []));
    }

    /**
     * Put what the meal is missing on the shopping list.
     */
    public static function addToShoppingListAction(): Action
    {
        return Action::make('addToShoppingList')
            ->label('Add to shopping list')
            ->icon(Heroicon::OutlinedShoppingCart)
            ->iconButton()
            ->color('gray')
            ->tooltip(fn (SavedMeal $record): string => 'Add to shopping list: '.$record->shortfall()->toBuy()
                ->map(fn (RecipeIngredient $line): string => $line->name)
                ->join(', '))
            ->visible(fn (SavedMeal $record): bool => $record->shortfall()->toBuy()->isNotEmpty())
            ->action(function (SavedMeal $record, AddToShoppingList $add): void {
                $added = $add->fromMeal($record);

                Notification::make()
                    ->title(e('Added '.collect($added)->join(', ', ' and ').' to the shopping list'))
                    ->success()
                    ->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageSavedMeals::route('/'),
        ];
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
}
