<?php

namespace App\Filament\Resources\Recipes;

use App\Enums\Availability;
use App\Enums\Course;
use App\Enums\Diet;
use App\Enums\Protein;
use App\Enums\Readiness;
use App\Enums\StockLevel;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Filament\Resources\Recipes\Pages\CreateRecipe;
use App\Filament\Resources\Recipes\Pages\EditRecipe;
use App\Filament\Resources\Recipes\Pages\ListRecipes;
use App\Filament\Resources\Recipes\Pages\ViewRecipe;
use App\Filament\Resources\Recipes\RelationManagers\CookLogsRelationManager;
use App\Filament\Resources\Recipes\RelationManagers\VersionsRelationManager;
use App\Models\Builders\RecipeBuilder;
use App\Models\CookLog;
use App\Models\Equipment;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\Recipe;
use App\Models\RecipeEquipment;
use App\Models\RecipeIngredient;
use App\Models\RecipeSubstitute;
use App\Models\RecipeVariant;
use App\Models\SavedMeal;
use App\Support\Minutes;
use App\Support\StoreCost;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn as EntryTableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

/**
 * The cook's recipes, with what's in the kitchen for each. Added by hand, or by an assistant
 * over the MCP server.
 */
class RecipeResource extends Resource
{
    protected static ?string $model = Recipe::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * The most hands-on time the list's "Quick" filter lets through.
     */
    public const int QUICK_MINUTES = 30;

    private const string VARIANTS_DESCRIPTION = 'Ways to make it you pick before cooking: mild or hot, plain or blueberry. Name one of the ingredients to change its amount or leave it out, or a new one to add it.';

    private const string SUBSTITUTES_DESCRIPTION = 'What to use when you\'re out of an ingredient: no buttermilk, use milk and lemon juice.';

    private const string PREP_AHEAD_DESCRIPTION = 'What has to be started before the day you make it: brine the chicken, soak the beans, start the slow cooker that morning. The meal plan shows each on the right day. Thawing and shopping aren\'t needed here: the plan works those out from your kitchen.';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema(self::detailFields())
                    ->columns(2),
                Section::make('Ingredients')
                    ->schema([
                        self::ingredientsRepeater()
                            ->relationship()
                            ->orderColumn('sort'),
                    ]),
                Section::make('Substitutes')
                    ->description(self::SUBSTITUTES_DESCRIPTION)
                    ->schema([
                        self::substitutesRepeater(),
                    ]),
                Section::make('Variants')
                    ->description(self::VARIANTS_DESCRIPTION)
                    ->schema([
                        self::variantsRepeater(),
                    ]),
                Section::make('Equipment')
                    ->description('What not every kitchen has: a slow cooker, a Dutch oven, a tortilla press.')
                    ->schema([
                        self::equipmentRepeater()
                            ->relationship()
                            ->orderColumn('sort'),
                    ]),
                Section::make('Steps')
                    ->schema([self::stepsRepeater()]),
                Section::make('Ahead of time')
                    ->description(self::PREP_AHEAD_DESCRIPTION)
                    ->schema([self::prepAheadRepeater()]),
                Section::make('Version')
                    ->description(fn (?Recipe $record): string => 'This is version '.$record?->version.'. Saving a change to the ingredients, substitutes, variants, equipment, steps, what\'s done ahead or servings makes version '.($record?->version + 1).' and keeps this one in the history.')
                    ->schema([
                        Toggle::make('new_version')
                            ->label('Keep this version in the history')
                            ->helperText('Turn off to fix a mistake without making a new version.')
                            ->live()
                            ->dehydrated(false),
                        Textarea::make('version_note')
                            ->label('What changed and why')
                            ->rows(2)
                            ->maxLength(5_000)
                            ->placeholder('More salt: the last batch was bland.')
                            ->visible(fn (Get $get): bool => (bool) $get('new_version'))
                            ->dehydrated(false),
                        CheckboxList::make('used_notes')
                            ->label('Notes for next time this takes in')
                            ->helperText('They\'re marked as used in the new version.')
                            ->options(fn (?Recipe $record): array => $record?->waitingNotes()
                                ->mapWithKeys(fn (CookLog $log): array => [(string) $log->id => $log->summary()])
                                ->all() ?? [])
                            ->visible(fn (Get $get, ?Recipe $record): bool => $get('new_version') && $record?->waitingNotes()->isNotEmpty())
                            ->dehydrated(false),
                    ])
                    ->visibleOn('edit'),
                Section::make('Photos')
                    ->schema([
                        EquipmentResource::photoUpload('photos')
                            ->hiddenLabel()
                            ->directory(Recipe::PHOTO_DIRECTORY)
                            ->reorderable()
                            ->panelLayout('grid')
                            ->imageEditor()
                            ->openable()
                            ->preventFilePathTampering()
                            ->helperText('The original card or page, front and back, kept with the recipe.'),
                    ]),
            ])
            ->columns(1);
    }

    /**
     * @return list<Component>
     */
    private static function detailFields(): array
    {
        return [
            TextInput::make('name')
                ->required()
                ->maxLength(255)
                ->placeholder('Grandma\'s beef stew'),
            TextInput::make('servings')
                ->label('Serves or makes')
                ->integer()
                ->minValue(1)
                ->maxValue(999)
                ->placeholder('4'),
            ...self::minutesFields(),
            TextInput::make('source')
                ->maxLength(255)
                ->placeholder('Grandma\'s card, the back of the masa bag')
                ->columnSpanFull(),
            TextInput::make('cuisine')
                ->maxLength(100)
                ->placeholder('Italian, Mexican, Tex-Mex')
                ->datalist(fn (): array => Recipe::query()->cuisines()->all()),
            Select::make('course')
                ->options(Course::class)
                ->placeholder('—'),
            Select::make('protein')
                ->label('Main protein')
                ->options(Protein::class)
                ->placeholder('None'),
            CheckboxList::make('diets')
                ->label('Dietary')
                ->options(Diet::class)
                ->columns(2),
            TagsInput::make('tags')
                ->placeholder('Weeknight, holiday, kid favorite')
                ->suggestions(fn (): array => Recipe::query()->tagsInUse()->all())
                ->nestedRecursiveRules(['max:50'])
                ->columnSpanFull(),
            Textarea::make('notes')
                ->rows(2)
                ->placeholder('Freezes well. Dad likes extra garlic.')
                ->columnSpanFull(),
        ];
    }

    /**
     * How long a recipe or a meal takes, in a table: the hands-on time with the total under it.
     */
    public static function timeColumn(string $name = 'time'): TextColumn
    {
        return TextColumn::make($name)
            ->label('Time')
            ->state(fn (Recipe|SavedMeal $record): ?string => $record->timeLines()[0])
            ->description(fn (Recipe|SavedMeal $record): ?string => $record->timeLines()[1])
            ->placeholder('—');
    }

    /**
     * About what's missing comes to at the store, in a table, with what the figure leaves out
     * under it: for a recipe made the way that's closest, or for a meal.
     */
    public static function storeCostColumn(): TextColumn
    {
        return TextColumn::make('cost')
            ->label('At the store')
            ->state(fn (Recipe|SavedMeal $record): ?string => self::storeCost($record)->about())
            ->description(fn (Recipe|SavedMeal $record): ?string => self::storeCost($record)->plus())
            ->placeholder('—');
    }

    private static function storeCost(Recipe|SavedMeal $record): StoreCost
    {
        return $record instanceof Recipe ? $record->closestShortfall()->storeCost() : $record->storeCost();
    }

    /**
     * How long it keeps the cook busy and how long from starting to the table, for a recipe
     * and for a meal.
     *
     * @return list<TextInput>
     */
    public static function minutesFields(): array
    {
        return [
            TextInput::make('hands_on_minutes')
                ->label('Hands-on time')
                ->integer()
                ->minValue(1)
                ->maxValue(Recipe::MAX_MINUTES)
                ->suffix('min')
                ->placeholder('25'),
            TextInput::make('total_minutes')
                ->label('Total time')
                ->integer()
                ->minValue(1)
                ->maxValue(Recipe::MAX_MINUTES)
                ->suffix('min')
                ->placeholder('70')
                ->helperText('From starting to the table, with the simmering or baking.'),
        ];
    }

    /**
     * Ingredient lines. Names that aren't in the catalog are added to it as one-offs when saved.
     */
    private static function ingredientsRepeater(): Repeater
    {
        return Repeater::make('ingredients')
            ->hiddenLabel()
            ->table([
                TableColumn::make('Amount')->width('9rem'),
                TableColumn::make('Ingredient')->markAsRequired(),
                TableColumn::make('Note')->width('13rem'),
                TableColumn::make('Optional')->width('6rem'),
            ])
            ->compact()
            ->defaultItems(0)
            ->addActionLabel('Add an ingredient')
            ->schema([
                TextInput::make('quantity')
                    ->maxLength(100),
                self::ingredientNameInput(),
                TextInput::make('note')
                    ->maxLength(255),
                Checkbox::make('is_optional'),
            ]);
    }

    /**
     * An ingredient line's name: catalog names to pick from, and a note when the catalog hasn't
     * got it.
     */
    public static function ingredientNameInput(): TextInput
    {
        return TextInput::make('name')
            ->required()
            ->maxLength(255)
            ->datalist(fn (): array => Ingredient::query()->orderBy('name')->pluck('name')->all())
            ->belowContent(fn (Get $get): ?string => filled($get('name')) && Ingredient::query()->named((string) $get('name'))->doesntExist()
                ? 'New: added to your ingredients'
                : null);
    }

    /**
     * Substitutes, each for one of the ingredients in the form, with lines of their own.
     */
    private static function substitutesRepeater(): Repeater
    {
        $lines = Repeater::make('ingredients')
            ->label('Use')
            ->table([
                TableColumn::make('Amount')->width('9rem'),
                TableColumn::make('Ingredient')->markAsRequired(),
            ])
            ->compact()
            ->minItems(1)
            ->defaultItems(1)
            ->addActionLabel('Add an ingredient')
            ->schema([
                TextInput::make('quantity')
                    ->maxLength(100),
                self::ingredientNameInput(),
            ]);

        $substitutes = Repeater::make('substitutes')
            ->hiddenLabel()
            ->defaultItems(0)
            ->addActionLabel('Add a substitute')
            ->itemLabel(fn (array $state): ?string => filled($state['instead_of'] ?? null) ? 'Instead of '.$state['instead_of'] : null)
            ->schema([
                Select::make('instead_of')
                    ->label('Instead of')
                    ->options(fn (Get $get): array => collect(Arr::wrap($get('../../ingredients')))
                        ->map(fn (mixed $line): string => is_array($line) ? trim((string) ($line['name'] ?? '')) : '')
                        ->filter()
                        ->unique()
                        ->mapWithKeys(fn (string $name): array => [$name => $name])
                        ->all())
                    ->required(),
                TextInput::make('note')
                    ->maxLength(255)
                    ->placeholder('Let it sit 5 minutes'),
                $lines
                    ->relationship()
                    ->orderColumn('sort')
                    ->columnSpanFull(),
            ])
            ->columns(2);

        return $substitutes->relationship()->orderColumn('sort');
    }

    /**
     * Variants, each with its changes to the ingredients.
     */
    private static function variantsRepeater(): Repeater
    {
        $changes = Repeater::make('ingredients')
            ->label('Changes to the ingredients')
            ->table([
                TableColumn::make('Amount')->width('9rem'),
                TableColumn::make('Ingredient')->markAsRequired(),
                TableColumn::make('Note')->width('13rem'),
                TableColumn::make('Leave out')->width('6rem'),
            ])
            ->compact()
            ->defaultItems(1)
            ->addActionLabel('Add a change')
            ->schema([
                TextInput::make('quantity')
                    ->maxLength(100),
                self::ingredientNameInput(),
                TextInput::make('note')
                    ->maxLength(255),
                Checkbox::make('is_left_out'),
            ]);

        $variants = Repeater::make('variants')
            ->hiddenLabel()
            ->defaultItems(0)
            ->addActionLabel('Add a variant')
            ->itemLabel(fn (array $state): ?string => filled($state['name'] ?? null) ? (string) $state['name'] : null)
            ->schema([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->placeholder('Hot'),
                Textarea::make('notes')
                    ->rows(1)
                    ->placeholder('Keep the seeds in.'),
                $changes
                    ->relationship()
                    ->orderColumn('sort')
                    ->columnSpanFull(),
            ])
            ->columns(2);

        return $variants->relationship()->orderColumn('sort');
    }

    private static function equipmentRepeater(): Repeater
    {
        return Repeater::make('equipment')
            ->hiddenLabel()
            ->table([
                TableColumn::make('Equipment')->markAsRequired(),
            ])
            ->compact()
            ->defaultItems(0)
            ->addActionLabel('Add equipment')
            ->schema([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->datalist(fn (): array => Equipment::query()->orderBy('name')->pluck('name')->all())
                    ->belowContent(fn (Get $get): ?string => filled($get('name')) && Equipment::query()->named((string) $get('name'))->doesntExist()
                        ? 'Not in your equipment'
                        : null),
            ]);
    }

    private static function stepsRepeater(): Repeater
    {
        return Repeater::make('steps')
            ->hiddenLabel()
            ->simple(
                Textarea::make('step')
                    ->required()
                    ->rows(2),
            )
            ->itemNumbers()
            ->defaultItems(0)
            ->addActionLabel('Add a step');
    }

    /**
     * What to do before the day it's made, kept on the recipe as a list of tasks and days before.
     */
    private static function prepAheadRepeater(): Repeater
    {
        return Repeater::make('prep_ahead')
            ->hiddenLabel()
            ->table([
                TableColumn::make('What to do')->markAsRequired(),
                TableColumn::make('When')->width('14rem'),
            ])
            ->compact()
            ->reorderable(false)
            ->defaultItems(0)
            ->addActionLabel('Add something to do ahead')
            ->schema([
                TextInput::make('task')
                    ->required()
                    ->maxLength(1_000)
                    ->placeholder('Brine the chicken'),
                TextInput::make('days_before')
                    ->integer()
                    ->minValue(0)
                    ->maxValue(Recipe::MAX_DAYS_BEFORE)
                    ->default(1)
                    ->required()
                    ->suffix('days before')
                    ->belowContent('0 is earlier that day'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Ingredients')
                    ->description(fn (mixed $livewire): ?string => self::ingredientsDescription($livewire))
                    ->schema([
                        RepeatableEntry::make('ingredients')
                            ->hiddenLabel()
                            ->state(fn (Recipe $record, mixed $livewire): Collection => $record->linesFor(self::variant($livewire)))
                            ->table([
                                EntryTableColumn::make('Amount')->width('9rem'),
                                EntryTableColumn::make('Ingredient'),
                                EntryTableColumn::make('In the kitchen'),
                            ])
                            ->schema([
                                TextEntry::make('quantity')
                                    ->label('Amount')
                                    ->state(fn (RecipeIngredient $record, mixed $livewire): ?string => $record->quantityFor(self::scale($livewire)))
                                    ->placeholder('—'),
                                TextEntry::make('name')
                                    ->label('Ingredient')
                                    ->weight('medium')
                                    ->belowContent(fn (RecipeIngredient $record, mixed $livewire): ?HtmlString => self::lineDetails($record, self::scale($livewire), self::variant($livewire))),
                                TextEntry::make('availability')
                                    ->label('In the kitchen')
                                    ->state(fn (RecipeIngredient $record): string => $record->isCoveredBySubstitute() ? 'Substitute on hand' : $record->availability()->getLabel())
                                    ->badge()
                                    ->color(fn (RecipeIngredient $record): string => $record->isCoveredBySubstitute() ? 'info' : $record->availability()->getColor())
                                    ->belowContent(fn (RecipeIngredient $record): ?string => collect([
                                        $record->whereItIs(),
                                        $record->isOnShoppingList() ? 'On the shopping list' : null,
                                    ])->filter()->join(' · ') ?: null),
                            ])
                            ->placeholder('No ingredients yet.'),
                    ])
                    ->columnSpan(['lg' => 2]),
                Section::make('Equipment')
                    ->schema([
                        RepeatableEntry::make('equipment')
                            ->hiddenLabel()
                            ->contained(false)
                            ->schema([
                                TextEntry::make('name')
                                    ->hiddenLabel()
                                    ->weight('medium'),
                                TextEntry::make('in_kitchen')
                                    ->hiddenLabel()
                                    ->state(fn (RecipeEquipment $record): string => $record->isInKitchen() ? 'Have it' : 'Don\'t have')
                                    ->badge()
                                    ->color(fn (RecipeEquipment $record): string => $record->isInKitchen() ? 'success' : 'danger'),
                            ])
                            ->columns(2)
                            ->placeholder('Nothing special.'),
                    ])
                    ->columnSpan(['lg' => 1]),
                Section::make('Steps')
                    ->schema([
                        TextEntry::make('prep_ahead')
                            ->label('Ahead of time')
                            ->state(fn (Recipe $record): array => array_map(
                                fn (array $step): string => Recipe::daysBeforeLabel($step['days_before']).': '.$step['task'],
                                $record->prepAhead(),
                            ))
                            ->listWithLineBreaks()
                            ->visible(fn (Recipe $record): bool => $record->prepAhead() !== []),
                        TextEntry::make('steps')
                            ->hiddenLabel()
                            ->state(fn (Recipe $record): array => collect($record->steps ?? [])
                                ->values()
                                ->map(fn (string $step, int $index): string => ($index + 1).'. '.$step)
                                ->all())
                            ->listWithLineBreaks()
                            ->placeholder('No steps yet.'),
                    ])
                    ->columnSpan(['lg' => 2]),
                Section::make('About')
                    ->schema([
                        TextEntry::make('makes')
                            ->label('Restocks your')
                            ->state(fn (Recipe $record, mixed $livewire): ?string => $record->makesAs(self::variant($livewire))?->name)
                            ->weight('medium')
                            ->belowContent(fn (Recipe $record, mixed $livewire): ?string => self::batchOnHand($record->makesAs(self::variant($livewire))))
                            ->visible(fn (Recipe $record, mixed $livewire): bool => $record->makesAs(self::variant($livewire)) !== null),
                        TextEntry::make('servings')
                            ->label('Serves or makes')
                            ->placeholder('—'),
                        TextEntry::make('time')
                            ->state(fn (Recipe $record): ?string => $record->timeLabel())
                            ->visible(fn (Recipe $record): bool => $record->timeLabel() !== null),
                        TextEntry::make('kind')
                            ->label('Cuisine and course')
                            ->state(fn (Recipe $record): ?string => collect([$record->cuisine, $record->course?->getLabel()])->filter()->join(' · ') ?: null)
                            ->placeholder('—'),
                        TextEntry::make('protein')
                            ->label('Main protein')
                            ->visible(fn (Recipe $record): bool => $record->protein !== null),
                        TextEntry::make('dietary')
                            ->label('Dietary')
                            ->state(fn (Recipe $record): array => array_map(fn (Diet $diet): string => $diet->getLabel(), $record->dietList()))
                            ->badge()
                            ->color('success')
                            ->visible(fn (Recipe $record): bool => $record->dietList() !== []),
                        TextEntry::make('tags')
                            ->badge()
                            ->visible(fn (Recipe $record): bool => filled($record->tags)),
                        TextEntry::make('version')
                            ->state(fn (Recipe $record): string => 'Version '.$record->version)
                            ->belowContent(fn (Recipe $record): ?string => $record->version > 1 ? 'Earlier versions are under Versions below.' : null),
                        TextEntry::make('source')
                            ->placeholder('—'),
                        TextEntry::make('notes')
                            ->placeholder('—'),
                        ImageEntry::make('photos')
                            ->imageHeight('10rem')
                            ->checkFileExistence(false)
                            ->belowContent(fn (Recipe $record): ?HtmlString => self::photoLinks($record))
                            ->visible(fn (Recipe $record): bool => filled($record->photos)),
                    ])
                    ->columnSpan(['lg' => 1]),
            ])
            ->columns(['lg' => 3]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(Recipe::KITCHEN)
                ->withMax('cookLogs', 'cooked_on'))
            ->recordUrl(fn (Recipe $record): string => self::getUrl('view', ['record' => $record]))
            ->defaultSort('name')
            ->paginated([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(50)
            ->emptyStateIcon(Heroicon::OutlinedBookOpen)
            ->emptyStateHeading('No recipes yet')
            ->emptyStateDescription('Type one in, or ask Claude to save one from a web page or a photo of the card.')
            ->columns([
                ImageColumn::make('photos')
                    ->label('')
                    ->imageHeight(48)
                    ->square()
                    ->limit(1)
                    ->checkFileExistence(false),
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Recipe $record): ?string => $record->source),
                TextColumn::make('cuisine')
                    ->description(fn (Recipe $record): ?string => $record->course?->getLabel())
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('ready')
                    ->label('What it takes')
                    ->state(fn (Recipe $record): Readiness => $record->closestShortfall()->readiness())
                    ->badge()
                    ->description(fn (Recipe $record): ?string => $record->closestShortfall()->summary())
                    ->wrap(),
                TextColumn::make('cook_logs_max_cooked_on')
                    ->label('Last made')
                    ->date('M j, Y')
                    ->placeholder('Not yet')
                    ->sortable(),
                self::timeColumn('hands_on_minutes')
                    ->sortable(query: fn (RecipeBuilder $query, string $direction): RecipeBuilder => $query->orderBy('hands_on_minutes', $direction))
                    ->toggleable(),
                TextColumn::make('servings')
                    ->label('Serves')
                    ->numeric()
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                Filter::make('quick')
                    ->label('Quick: '.Minutes::format(self::QUICK_MINUTES).' hands-on or less')
                    ->query(fn (RecipeBuilder $query): RecipeBuilder => $query->handsOnWithin(self::QUICK_MINUTES)),
                SelectFilter::make('cuisine')
                    ->options(fn (): array => Recipe::query()->cuisines()->mapWithKeys(fn (string $cuisine): array => [$cuisine => $cuisine])->all())
                    ->multiple(),
                SelectFilter::make('course')
                    ->options(Course::class)
                    ->multiple(),
                SelectFilter::make('protein')
                    ->label('Main protein')
                    ->options(Protein::class)
                    ->multiple(),
                SelectFilter::make('diets')
                    ->label('Dietary')
                    ->options(Diet::class)
                    ->multiple()
                    ->query(fn (RecipeBuilder $query, array $data): RecipeBuilder => $query->whereDiet(...array_map(Diet::from(...), $data['values'] ?? []))),
                SelectFilter::make('tags')
                    ->options(fn (): array => Recipe::query()->tagsInUse()->mapWithKeys(fn (string $tag): array => [$tag => $tag])->all())
                    ->query(fn (RecipeBuilder $query, array $data): RecipeBuilder => filled($data['value'] ?? null) ? $query->whereTag($data['value']) : $query),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            CookLogsRelationManager::class,
            VersionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRecipes::route('/'),
            'create' => CreateRecipe::route('/create'),
            'view' => ViewRecipe::route('/{record}'),
            'edit' => EditRecipe::route('/{record}/edit'),
        ];
    }

    /**
     * How much the recipe page is scaled by; 1 anywhere else.
     */
    private static function scale(mixed $livewire): float
    {
        return $livewire instanceof ViewRecipe ? $livewire->scale() : 1.0;
    }

    /**
     * The variant the recipe page is showing; none anywhere else.
     */
    private static function variant(mixed $livewire): ?RecipeVariant
    {
        return $livewire instanceof ViewRecipe ? $livewire->variant() : null;
    }

    /**
     * The variant being made and its notes, and how much it's scaled.
     */
    private static function ingredientsDescription(mixed $livewire): ?string
    {
        $scale = self::scale($livewire);
        $variant = self::variant($livewire);

        return collect([
            $variant === null ? null : 'Making it '.$variant->name.(filled($variant->notes) ? ': '.rtrim($variant->notes, '.').'.' : '.'),
            $scale == 1 ? null : 'Scaled '.ViewRecipe::formatScale($scale).'. Amounts Mitchen can\'t read, like "a pinch", stay as written.',
        ])->filter()->join(' ') ?: null;
    }

    /**
     * Under an ingredient: its note, whether it's optional or the variant's, what getting more
     * takes when it's low or out, and what to use instead.
     */
    private static function lineDetails(RecipeIngredient $line, float $scale, ?RecipeVariant $variant): ?HtmlString
    {
        $needsMore = ! in_array($line->availability(), [Availability::OnHand, Availability::Ripening], true);
        $madeFrom = $needsMore ? $line->ingredient?->madeFrom : null;

        $details = collect([
            collect([
                $line->note,
                $line->is_optional ? 'optional' : null,
                $variant !== null && $line->variant_id === $variant->id ? 'for '.$variant->name : null,
                $line->availability() === Availability::Ripening ? $line->ripeningLabel() : null,
                $needsMore && $line->ingredient?->needsLeadTime() ? $line->ingredient->leadTime() : null,
            ])->filter()->join(' · '),
            ...$line->substitutes()->map(fn (RecipeSubstitute $substitute): string => 'Or '.$substitute->describe($scale)
                .(filled($substitute->note) ? ' ('.$substitute->note.')' : '')),
        ])
            ->filter()
            ->map(fn (string $detail): string => e($detail))
            // Something homemade that's low or out: a link to the recipe a batch is made from.
            ->when($madeFrom !== null, fn (BaseCollection $details) => $details->push(
                'Make it: <a href="'.e(self::getUrl('view', ['record' => $madeFrom])).'" style="text-decoration: underline;">'.e($line->ingredient->madeFromLabel()).'</a>',
            ));

        return $details->isEmpty() ? null : new HtmlString($details->join('<br>'));
    }

    /**
     * What's in the kitchen of the homemade ingredient a recipe makes: "Low · Fridge", "None on
     * hand". Null when it makes none.
     */
    private static function batchOnHand(?Ingredient $ingredient): ?string
    {
        if ($ingredient === null) {
            return null;
        }

        $onHand = $ingredient->inventoryItems
            ->reject(fn (InventoryItem $item): bool => $item->quantity->level === StockLevel::Out)
            ->map(fn (InventoryItem $item): string => ($item->quantity->format() ?: 'Some').' · '.$item->location->getLabel()
                .($item->ripeningUntil() === null ? '' : ', ready '.$item->ripeningUntil()->format('M j')))
            ->join('; ');

        return $onHand === '' ? 'None on hand. "Made it" puts a batch away.' : 'On hand: '.$onHand.'.';
    }

    /**
     * Links to the full-size photos, to read the card.
     */
    private static function photoLinks(Recipe $record): ?HtmlString
    {
        $links = collect($record->photos ?? [])
            ->values()
            ->map(fn (string $path, int $index): string => sprintf(
                '<a href="%s" target="_blank" rel="noopener" style="text-decoration: underline">Photo %d</a>',
                e(Storage::temporaryUrl($path, now()->addHour())),
                $index + 1,
            ));

        return $links->isEmpty() ? null : new HtmlString('Full size: '.$links->join(' · '));
    }
}
