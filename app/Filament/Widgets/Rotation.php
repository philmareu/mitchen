<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\SavedMeals\SavedMealResource;
use App\Models\Builders\SavedMealBuilder;
use App\Models\SavedMeal;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Livewire\Attributes\On;

/**
 * The rotation: the cook's regular meals, the one had longest ago first, with what each takes
 * right now. Only shown once there's a meal in the rotation.
 */
class Rotation extends TableWidget
{
    protected static ?int $sort = -1;

    protected static ?string $heading = 'Your rotation';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return SavedMeal::query()->inRotation()->exists();
    }

    #[On('inventory-updated')]
    public function refreshAfterQuickUpdate(): void
    {
        // Re-rendering re-runs the table query.
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): SavedMealBuilder => SavedMeal::query()
                ->inRotation()
                ->withKitchen()
                ->withLastHad()
                ->longestSinceHad())
            ->paginated([10, 25, 50])
            ->headerActions([
                Action::make('meals')
                    ->label('All meals')
                    ->link()
                    ->icon(Heroicon::OutlinedRectangleGroup)
                    ->url(SavedMealResource::getUrl()),
            ])
            ->columns(SavedMealResource::columns())
            ->recordActions([
                SavedMealResource::planAction(),
                SavedMealResource::hadItAction(),
                SavedMealResource::addToShoppingListAction(),
            ]);
    }
}
