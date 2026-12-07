<?php

namespace App\Filament\Resources\Ingredients;

use App\Enums\IngredientCategory;
use App\Enums\Sourcing;
use App\Filament\Resources\Ingredients\Pages\ManageIngredients;
use App\Filament\Resources\InventoryItems\InventoryItemResource;
use App\Models\Builders\IngredientBuilder;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\Recipe;
use App\Models\RecipeVariant;
use App\Support\Quantity;
use App\Support\UnreadableQuantity;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class IngredientResource extends Resource
{
    protected static ?string $model = Ingredient::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components(self::formFields());
    }

    /**
     * Also used to create an ingredient on the fly from the inventory form.
     *
     * @return list<Component>
     */
    public static function formFields(): array
    {
        return [
            TextInput::make('name')
                ->required()
                ->maxLength(255)
                ->unique(ignoreRecord: true),
            Select::make('category')
                ->options(IngredientCategory::class),
            Toggle::make('is_core')
                ->label('Core ingredient')
                ->helperText('A staple you always keep on hand. When it runs low it goes on the restock list. Leave off for one-offs bought for a single recipe.')
                ->live()
                ->columnSpanFull(),
            TextInput::make('restock_point')
                ->label('Restock when down to')
                ->placeholder('low')
                ->helperText('An amount such as "¼ jar", "2 cans" or "1 lb", or "out" to wait until it\'s gone. Blank means when it\'s low or out.')
                ->formatStateUsing(fn (mixed $record): ?string => $record instanceof Ingredient ? ($record->restock_point->format() ?: null) : null)
                ->live(debounce: 400)
                ->hint(fn (?string $state): ?string => InventoryItemResource::readsAs($state))
                ->visible(fn (Get $get): bool => (bool) $get('is_core'))
                ->rules([InventoryItemResource::quantityRule(), self::restockPointRule()])
                ->columnSpanFull(),
            TextInput::make('stock_target')
                ->label('Stock up to')
                ->placeholder('10 lb, 4 cans, a dozen…')
                ->helperText(fn (Get $get): string => self::sourcing($get) === Sourcing::Homemade
                    ? 'How much you like to have on hand. The restock list then says how much to make to get back to it. Blank leaves that up to you.'
                    : 'How much you like to have after a shop. The restock list and the shopping list then say how much to buy to get back to it. Blank leaves that up to you.')
                ->formatStateUsing(fn (mixed $record): ?string => $record instanceof Ingredient ? ($record->stock_target->format() ?: null) : null)
                ->live(debounce: 400)
                ->hint(fn (?string $state): ?string => InventoryItemResource::readsAs($state))
                ->visible(fn (Get $get): bool => (bool) $get('is_core'))
                ->rules([InventoryItemResource::quantityRule(), self::stockTargetRule()])
                ->columnSpanFull(),
            Toggle::make('always_on_hand')
                ->label('Always on hand')
                ->helperText('Never tracked and never out, like tap water or ice. Recipes count it as there.')
                ->columnSpanFull(),
            Radio::make('sourcing')
                ->label('Getting more')
                ->options(Sourcing::class)
                ->default(Sourcing::Grocery)
                ->required()
                ->live()
                ->columnSpanFull(),
            Select::make('made_from_recipe_id')
                ->label('Made from')
                ->options(fn (): array => Recipe::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->live()
                ->afterStateUpdated(fn (Set $set) => $set('made_from_variant', null))
                ->placeholder('No recipe')
                ->helperText('Your recipe for it. The restock list and the meal plan point to it, and "Made it" on that recipe puts the batch away.')
                ->rules([self::madeFromRule()])
                ->visible(fn (Get $get): bool => self::sourcing($get) === Sourcing::Homemade),
            Select::make('made_from_variant')
                ->label('Made as')
                ->options(fn (Get $get): array => self::variants($get('made_from_recipe_id')))
                ->placeholder('As written')
                ->helperText('The variant that makes this one: hot and mild salsa are two ingredients from one recipe.')
                ->visible(fn (Get $get): bool => self::sourcing($get) === Sourcing::Homemade && self::variants($get('made_from_recipe_id')) !== []),
            TextInput::make('batch')
                ->label('A batch makes')
                ->placeholder('1 pint, 2 jars, a dozen…')
                ->helperText('How much to put away when you\'ve made one. You can change it each time.')
                ->formatStateUsing(fn (mixed $record): ?string => $record instanceof Ingredient ? ($record->batch->format() ?: null) : null)
                ->live(debounce: 400)
                ->hint(fn (?string $state): ?string => InventoryItemResource::readsAs($state))
                ->rules([InventoryItemResource::quantityRule(), self::batchRule()])
                ->visible(fn (Get $get): bool => self::sourcing($get) === Sourcing::Homemade),
            TextInput::make('lead_days')
                ->label(fn (Get $get): string => self::sourcing($get) === Sourcing::Homemade ? 'Ready after' : 'How long it takes')
                ->integer()
                ->minValue(1)
                ->maxValue(365)
                ->suffix('days')
                ->placeholder(fn (Get $get): string => self::sourcing($get) === Sourcing::Homemade ? 'Right away' : '3')
                ->helperText(fn (Get $get): string => self::sourcing($get) === Sourcing::Homemade
                    ? 'How long a batch sits before it\'s ready: 3 days for quick pickles. Blank when it\'s ready as soon as it\'s made, like tortillas.'
                    : 'To get it in. When it\'s out, recipes that need it are suggested as Plan ahead, with this much notice.')
                ->visible(fn (Get $get): bool => (bool) self::sourcing($get)?->hasLeadDays())
                ->columnSpanFull(),
            Select::make('season')
                ->label('In season')
                ->multiple()
                ->options(collect(range(1, 12))
                    ->mapWithKeys(fn (int $month): array => [$month => CarbonImmutable::create(2000, $month, 1)->format('F')])
                    ->all())
                ->required()
                ->helperText('The months it\'s in the stores. Out of season, recipes that need it are suggested as Plan ahead.')
                ->visible(fn (Get $get): bool => self::sourcing($get) === Sourcing::Seasonal)
                ->columnSpanFull(),
            TextInput::make('thaw_days')
                ->label('Out of the freezer')
                ->integer()
                ->minValue(0)
                ->maxValue(14)
                ->suffix('days ahead')
                ->helperText('When all you have is frozen, a planned meal says to take it out this far ahead. Blank is a day ahead for meat and seafood and never for anything else. 0 if you cook it from frozen.'),
            TextInput::make('ripen_days')
                ->label('Ripens in')
                ->integer()
                ->minValue(0)
                ->maxValue(30)
                ->suffix('days')
                ->helperText('For something bought unripe, like avocados. When it\'s out, a planned meal says when to buy it by.'),
            Textarea::make('notes')
                ->rows(2)
                ->columnSpanFull(),
        ];
    }

    private static function sourcing(Get $get): ?Sourcing
    {
        $state = $get('sourcing');

        return $state instanceof Sourcing ? $state : Sourcing::tryFrom((string) $state);
    }

    /**
     * The variants of a recipe, by name.
     *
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
     * Fails a recipe (made as the variant picked) that's another ingredient's already
     * (Ingredient::madeFromProblem()).
     *
     * @return Closure(Get, mixed): (Closure(string, mixed, Closure): void)
     */
    public static function madeFromRule(): Closure
    {
        return fn (Get $get, mixed $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
            $recipe = Recipe::query()->with('variants')->find($value);
            $problem = $recipe === null ? null : Ingredient::madeFromProblem($recipe, $get('made_from_variant'), $record instanceof Ingredient ? $record : null);

            if ($problem !== null) {
                $fail($problem);
            }
        };
    }

    /**
     * Fails what a batch makes when it isn't an amount (Ingredient::batchProblem()).
     *
     * @return Closure(): (Closure(string, mixed, Closure): void)
     */
    public static function batchRule(): Closure
    {
        return fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
            try {
                $problem = Ingredient::batchProblem(Quantity::parse($value));
            } catch (UnreadableQuantity) {
                return;
            }

            if ($problem !== null) {
                $fail($problem);
            }
        };
    }

    /**
     * Fails a restock point Mitchen can read but can't use (Ingredient::restockPointProblem()).
     *
     * @return Closure(): (Closure(string, mixed, Closure): void)
     */
    public static function restockPointRule(): Closure
    {
        return fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
            try {
                $problem = Ingredient::restockPointProblem(Quantity::parse($value));
            } catch (UnreadableQuantity) {
                return;
            }

            if ($problem !== null) {
                $fail($problem);
            }
        };
    }

    /**
     * Fails a stock target that isn't an amount, or is no more than the restock point typed
     * above it (Ingredient::stockTargetProblem()).
     *
     * @return Closure(Get): (Closure(string, mixed, Closure): void)
     */
    public static function stockTargetRule(): Closure
    {
        return fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
            try {
                $problem = Ingredient::stockTargetProblem(Quantity::parse($value), Quantity::parse($get('restock_point')));
            } catch (UnreadableQuantity) {
                return;
            }

            if ($problem !== null) {
                $fail($problem);
            }
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['inventoryItems', 'lastPaid.purchase.store', 'madeFrom']))
            ->defaultSort('name')
            ->paginated([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(50)
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                IconColumn::make('is_core')
                    ->label('Core')
                    ->boolean()
                    ->trueIcon(Heroicon::Star)
                    ->trueColor('primary')
                    ->falseIcon(Heroicon::OutlinedMinus)
                    ->falseColor('gray')
                    ->sortable(),
                TextColumn::make('category')
                    ->badge()
                    ->color('gray')
                    ->sortable(),
                TextColumn::make('restock_point')
                    ->label('Restock at')
                    ->state(fn (Ingredient $record): ?string => $record->is_core ? ($record->restock_point->format() ?: 'Low') : null)
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('stock_target')
                    ->label('Stock up to')
                    ->state(fn (Ingredient $record): ?string => $record->is_core ? ($record->stock_target->format() ?: null) : null)
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('on_hand')
                    ->label('On hand')
                    ->state(fn (Ingredient $record): array => $record->inventoryItems
                        ->map(fn (InventoryItem $item): string => ($item->quantity->format() ?: 'On hand').' · '.$item->location->getLabel())
                        ->all())
                    ->badge()
                    ->color(fn (Ingredient $record): string => $record->needsRestocking() ? 'danger' : 'gray')
                    ->placeholder(fn (Ingredient $record): string => match (true) {
                        $record->always_on_hand => 'Always',
                        $record->is_core => 'None — restock',
                        default => 'None',
                    }),
                TextColumn::make('sourcing')
                    ->label('Getting more')
                    ->state(fn (Ingredient $record): ?string => $record->sourcing === Sourcing::Grocery ? null : Str::ucfirst((string) $record->leadTime()))
                    ->description(fn (Ingredient $record): ?string => $record->madeFrom === null ? null : 'From '.$record->madeFromLabel())
                    ->placeholder('Any store')
                    ->toggleable(),
                TextColumn::make('last_paid')
                    ->label('Last paid')
                    ->state(fn (Ingredient $record): ?string => $record->lastPaid?->formattedPrice())
                    ->description(fn (Ingredient $record): ?string => $record->lastPaid?->whereAndWhen())
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                TernaryFilter::make('is_core')
                    ->label('Core ingredients'),
                SelectFilter::make('category')
                    ->options(IngredientCategory::class),
                SelectFilter::make('sourcing')
                    ->label('Getting more')
                    ->options(Sourcing::class),
                Filter::make('needs_restock')
                    ->label('Needs restock')
                    ->query(fn (IngredientBuilder $query) => $query->needsRestock()),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->modalDescription('This also removes it from your inventory.'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageIngredients::route('/'),
        ];
    }
}
