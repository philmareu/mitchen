<?php

namespace App\Filament\Resources\SavedMeals\Pages;

use App\Filament\Resources\SavedMeals\SavedMealResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;

class ManageSavedMeals extends ManageRecords
{
    protected static string $resource = SavedMealResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Add meal')
                ->modalWidth(Width::ThreeExtraLarge),
        ];
    }
}
