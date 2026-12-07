<?php

namespace App\Filament\Widgets;

use App\Actions\AddToShoppingList;
use App\Actions\PlanMeal;
use App\Actions\RestockIngredient;
use App\Enums\Meal;
use App\Enums\StorageLocation;
use App\Filament\Pages\MealPlan;
use App\Filament\Resources\InventoryItems\InventoryItemResource;
use App\Filament\Resources\Recipes\RecipeResource;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\Recipe;
use App\Models\ShoppingListItem;
use App\Support\Quantity;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

/**
 * Core ingredients down to their restock point (by default low, out, or missing from the
 * inventory entirely), with how much to buy for those with a stock target and a way to put
 * them on the shopping list. The ones the cook makes say "Make" instead, with their recipe,
 * what it needs and a way to plan a batch: they're never put on the shopping list from here.
 */
class RestockList extends TableWidget
{
    protected static ?int $sort = 1;

    protected static ?string $heading = 'Restock list';

    #[On('inventory-updated')]
    public function refreshAfterQuickUpdate(): void
    {
        // Re-rendering re-runs the table query.
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Ingredient::query()
                ->needsRestock()
                ->with(['inventoryItems', 'shoppingListItems', ...array_map(fn (string $relation): string => "madeFrom.{$relation}", Recipe::KITCHEN)]))
            ->defaultSort('name')
            ->paginated([10, 25, 50])
            ->emptyStateIcon(Heroicon::OutlinedCheckBadge)
            ->emptyStateHeading('Nothing to restock')
            ->emptyStateDescription('Every core ingredient is on hand.')
            ->columns([
                TextColumn::make('name')
                    ->label('Ingredient')
                    ->wrap()
                    ->description(fn (Ingredient $record): ?string => collect([
                        $record->restock_point->isUnknown() ? null : 'Restock at '.$record->restock_point->format(),
                        $record->restockLabel(),
                        self::whatMakingTakes($record),
                        match (true) {
                            $record->shoppingListItems->contains(fn (ShoppingListItem $entry): bool => $entry->bought_at === null) => 'On the shopping list',
                            $record->isOnShoppingList() => 'Bought, not put away yet',
                            default => null,
                        },
                    ])->filter()->join(' · ') ?: null),
                TextColumn::make('status')
                    ->state(fn (Ingredient $record): array => $record->inventoryItems
                        ->map(fn (InventoryItem $item): string => $item->quantity->format().' · '.$item->location->getLabel())
                        ->all())
                    ->badge()
                    ->color('warning')
                    ->placeholder('Not stocked'),
            ])
            ->headerActions([
                Action::make('addAllToShoppingList')
                    ->label('Add all to shopping list')
                    ->icon(Heroicon::OutlinedShoppingCart)
                    ->color('gray')
                    ->visible(fn (): bool => Ingredient::query()->needsRestock()->storeBought()->notOnShoppingList()->exists())
                    ->action(function (AddToShoppingList $add): void {
                        Notification::make()
                            ->title(e('Added '.collect($add->restockList())->join(', ', ' and ').' to the shopping list'))
                            ->success()
                            ->send();
                    }),
            ])
            ->recordActions([
                Action::make('addToShoppingList')
                    ->label('Add to shopping list')
                    ->icon(Heroicon::OutlinedShoppingCart)
                    ->iconButton()
                    ->tooltip('Add to shopping list')
                    ->color('gray')
                    ->hidden(fn (Ingredient $record): bool => $record->isHomemade() || $record->isOnShoppingList())
                    ->action(function (Ingredient $record, AddToShoppingList $add): void {
                        $add->handle($record);

                        Notification::make()
                            ->title(e("{$record->name} is on the shopping list"))
                            ->success()
                            ->send();
                    }),
                Action::make('recipe')
                    ->label('Recipe')
                    ->icon(Heroicon::OutlinedBookOpen)
                    ->iconButton()
                    ->tooltip(fn (Ingredient $record): string => 'Open '.$record->madeFromLabel())
                    ->color('gray')
                    ->visible(fn (Ingredient $record): bool => $record->madeFrom !== null)
                    ->url(fn (Ingredient $record): string => RecipeResource::getUrl('view', ['record' => $record->madeFrom])),
                Action::make('planBatch')
                    ->label('Plan a batch')
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->iconButton()
                    ->tooltip('Plan a batch')
                    ->color('gray')
                    ->visible(fn (Ingredient $record): bool => $record->madeFrom !== null)
                    ->modalHeading(fn (Ingredient $record): string => "Plan a batch of {$record->name}")
                    ->modalDescription(fn (Ingredient $record): string => 'It goes on the meal plan as '.$record->madeFromLabel().', for the day you pick.')
                    ->modalSubmitActionLabel('Add to the plan')
                    ->modalWidth('md')
                    ->schema([
                        DatePicker::make('planned_on')
                            ->label('Day')
                            ->default(fn (): string => today()->toDateString())
                            ->minDate(today())
                            ->required(),
                    ])
                    ->action(function (Ingredient $record, array $data, PlanMeal $plan): void {
                        $entry = $plan->handle(CarbonImmutable::parse($data['planned_on']), Meal::Other, $record->madeFrom, $record->madeFromVariant()?->name);

                        Notification::make()
                            ->title(e("Planned {$entry->title()} for {$entry->slot()}"))
                            ->actions([
                                Action::make('open')
                                    ->label('Open the meal plan')
                                    ->url(MealPlan::getUrl()),
                            ])
                            ->success()
                            ->send();
                    }),
                Action::make('restock')
                    ->label('Restocked')
                    ->icon(Heroicon::OutlinedArchiveBoxArrowDown)
                    ->modalHeading(fn (Ingredient $record): string => "Restock {$record->name}")
                    ->modalSubmitActionLabel('Save')
                    ->modalWidth('md')
                    ->schema([
                        InventoryItemResource::quantityInput()
                            // What a batch makes, for something homemade.
                            ->formatStateUsing(fn (Ingredient $record): ?string => $record->batch->format() ?: null)
                            ->label(fn (Ingredient $record): string => $record->isHomemade() ? 'How much did you make?' : 'How much did you get?'),
                        Select::make('location')
                            ->options(StorageLocation::class)
                            ->default(fn (Ingredient $record): StorageLocation => $record->inventoryItems->first()->location ?? StorageLocation::Pantry)
                            ->required(),
                        DatePicker::make('ready_on')
                            ->label('Ready on')
                            ->default(fn (Ingredient $record): ?string => $record->readyWhenMade()?->toDateString())
                            ->helperText('When a batch has to sit first. Blank when it\'s ready now.')
                            ->visible(fn (Ingredient $record): bool => $record->isHomemade()),
                    ])
                    ->action(function (Ingredient $record, array $data, RestockIngredient $restock): void {
                        $location = $data['location'] instanceof StorageLocation ? $data['location'] : StorageLocation::from($data['location']);
                        $readyOn = filled($data['ready_on'] ?? null) ? CarbonImmutable::parse($data['ready_on']) : null;

                        $restock->handle($record, Quantity::parse($data['quantity'] ?? null), $location, $readyOn);
                        // It's in the kitchen now, so it comes off the shopping list, ticked or not.
                        $record->shoppingListItems()->delete();

                        Notification::make()
                            ->title(e("{$record->name} restocked"))
                            ->success()
                            ->send();
                    }),
            ]);
    }

    /**
     * For something the cook makes from a recipe: whether the kitchen has what a batch takes.
     */
    private static function whatMakingTakes(Ingredient $ingredient): ?string
    {
        $missing = $ingredient->makingShortfall()?->describe();

        return match (true) {
            $missing === null => null,
            $missing === '' => 'You have what it takes',
            default => 'Needs '.$missing,
        };
    }
}
