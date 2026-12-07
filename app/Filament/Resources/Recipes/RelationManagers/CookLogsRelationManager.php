<?php

namespace App\Filament\Resources\Recipes\RelationManagers;

use App\Actions\PutAwayBatch;
use App\Enums\StorageLocation;
use App\Filament\Resources\InventoryItems\InventoryItemResource;
use App\Filament\Resources\Recipes\Pages\ViewRecipe;
use App\Models\CookLog;
use App\Models\Ingredient;
use App\Models\Recipe;
use App\Models\RecipeVariant;
use App\Support\Quantity;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;

/**
 * Each time the cook made the recipe, on the recipe page. Entries are added with "Made it"
 * in the page header and edited here, for thoughts that come days later.
 */
class CookLogsRelationManager extends RelationManager
{
    protected static string $relationship = 'cookLogs';

    protected static ?string $title = 'Cook log';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $pageClass === ViewRecipe::class;
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    /**
     * The fields "Made it" adds for a batch to put away, and what a cook log entry is made of.
     */
    private const array BATCH_FIELDS = ['batch_quantity', 'batch_location', 'batch_ready_on'];

    /**
     * "Made it": the cook log's fields, and for a recipe a homemade ingredient is made from,
     * where the batch goes. Made as another variant, it may be another ingredient (hot salsa).
     *
     * @return list<Component>
     */
    public static function madeItFields(Recipe $recipe, float $scale = 1): array
    {
        return [
            ...self::fields($recipe, function (Get $get, Set $set) use ($recipe, $scale): void {
                foreach (self::batchDefaults($recipe, $get('variant'), $scale, $get('cooked_on')) + array_fill_keys(self::BATCH_FIELDS, null) as $field => $value) {
                    $set($field, $value);
                }
            }),
            Fieldset::make(fn (Get $get): string => 'Put away the '.self::made($recipe, $get('variant'))?->name)
                ->columns(1)
                ->visible(fn (Get $get): bool => self::made($recipe, $get('variant')) !== null)
                ->schema([
                    TextInput::make('batch_quantity')
                        ->label('How much it made')
                        ->placeholder('1 pint, 2 jars, a dozen…')
                        ->helperText('It goes into your inventory. Leave blank to skip that.')
                        ->live(debounce: 400)
                        ->hint(fn (?string $state): ?string => InventoryItemResource::readsAs($state))
                        ->rules([InventoryItemResource::quantityRule()]),
                    Select::make('batch_location')
                        ->label('Where')
                        ->options(StorageLocation::class)
                        ->requiredWith('batch_quantity'),
                    DatePicker::make('batch_ready_on')
                        ->label('Ready on')
                        ->helperText('When it has to sit first, like pickles. Blank when it\'s ready now.'),
                ]),
        ];
    }

    /**
     * What "Made it" starts the batch fields with: what a batch makes (scaled), where it's
     * kept, and the day it's ready when it has to sit. Empty when the recipe, made that way,
     * isn't what any ingredient is made from.
     *
     * @return array<string, string|null>
     */
    public static function batchDefaults(Recipe $recipe, ?string $variant, float $scale = 1, mixed $madeOn = null): array
    {
        $ingredient = self::made($recipe, $variant);

        return $ingredient === null ? [] : [
            'batch_quantity' => $ingredient->batch->isUnknown() ? null : $ingredient->batch->times($scale)->format(),
            'batch_location' => $ingredient->whereItGoes()->value,
            'batch_ready_on' => $ingredient->readyWhenMade(filled($madeOn) ? CarbonImmutable::parse((string) $madeOn) : null)?->toDateString(),
        ];
    }

    /**
     * After "Made it": the batch goes into the inventory when the form says how much it made.
     * Returns what to tell the cook, or null when nothing was put away.
     *
     * @param  array<string, mixed>  $data
     */
    public static function putBatchAway(Recipe $recipe, array $data): ?string
    {
        $ingredient = self::made($recipe, $data['variant'] ?? null);

        if ($ingredient === null || blank($data['batch_quantity'] ?? null)) {
            return null;
        }

        $location = $data['batch_location'] ?? null;

        $item = app(PutAwayBatch::class)->handle(
            $ingredient,
            Quantity::parse($data['batch_quantity']),
            $location instanceof StorageLocation ? $location : StorageLocation::tryFrom((string) $location),
            filled($data['batch_ready_on'] ?? null) ? CarbonImmutable::parse($data['batch_ready_on']) : null,
        );

        return PutAwayBatch::describe($ingredient, $item);
    }

    /**
     * What "Made it" saves on the cook log: its form without the batch fields.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function logData(array $data): array
    {
        return array_diff_key($data, array_flip(self::BATCH_FIELDS));
    }

    /**
     * The homemade ingredient the recipe makes as a variant (by name), if any.
     */
    private static function made(Recipe $recipe, mixed $variant): ?Ingredient
    {
        return $recipe->makesAs(blank($variant) ? null : $recipe->variants->first(
            fn (RecipeVariant $candidate): bool => mb_strtolower($candidate->name) === mb_strtolower(trim((string) $variant)),
        ));
    }

    /**
     * Also used by "Made it", which follows the variant picked.
     *
     * @param  (Closure(Get, Set): void)|null  $afterVariantUpdated
     * @return list<Component>
     */
    public static function fields(Recipe $recipe, ?Closure $afterVariantUpdated = null): array
    {
        // On the cook log it's the entry; for "Made it" the recipe.
        $madeAs = fn (mixed $record): ?string => $record instanceof CookLog ? $record->variant : null;

        return [
            DatePicker::make('cooked_on')
                ->label('Made on')
                ->required()
                ->maxDate(today())
                ->default(today()),
            Select::make('variant')
                ->options(fn (mixed $record): array => $recipe->variants
                    ->pluck('name')
                    ->when(filled($madeAs($record)), fn (Collection $names) => $names->push($madeAs($record)))
                    ->unique()
                    ->mapWithKeys(fn (string $name): array => [$name => $name])
                    ->all())
                ->placeholder('As written')
                ->live(condition: $afterVariantUpdated !== null)
                ->afterStateUpdated($afterVariantUpdated)
                ->visible(fn (mixed $record): bool => $recipe->variants->isNotEmpty() || filled($madeAs($record))),
            Textarea::make('thoughts')
                ->label('How it turned out')
                ->rows(2)
                ->maxLength(5_000)
                ->placeholder('Good, but a bit sharp. Better on day three.'),
            Textarea::make('next_time')
                ->label('Next time')
                ->rows(2)
                ->maxLength(5_000)
                ->placeholder('More salt, a little less vinegar.')
                ->helperText('They wait on the recipe until an edit works them into a new version.'),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components(self::fields($this->recipe()))
            ->columns(1);
    }

    private function recipe(): Recipe
    {
        /** @var Recipe */
        return $this->getOwnerRecord();
    }

    /**
     * "Made it" in the page header adds entries.
     */
    #[On('cook-log-updated')]
    public function refreshCookLog(): void {}

    public function table(Table $table): Table
    {
        return $table
            ->recordTitle(fn (CookLog $record): string => 'the entry for '.$record->cooked_on->format('M j'))
            ->emptyStateIcon(Heroicon::OutlinedClipboardDocumentList)
            ->emptyStateHeading('Not made yet')
            ->emptyStateDescription('Press "Made it" after you cook this, and note what to change next time.')
            ->columns([
                TextColumn::make('cooked_on')
                    ->label('Made')
                    ->date('M j, Y')
                    ->description(fn (CookLog $record): string => $record->madeAs()),
                TextColumn::make('thoughts')
                    ->label('How it turned out')
                    ->wrap()
                    ->placeholder('—'),
                TextColumn::make('next_time')
                    ->label('Next time')
                    ->wrap()
                    ->placeholder('—')
                    ->description(fn (CookLog $record): ?string => match (true) {
                        $record->used_in_version !== null => 'Used in version '.$record->used_in_version,
                        $record->isWaiting() => 'Not in the recipe yet',
                        default => null,
                    }),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalHeading('Edit the cook log')
                    ->after(fn () => $this->dispatch('cook-log-updated')),
                DeleteAction::make()
                    ->after(fn () => $this->dispatch('cook-log-updated')),
            ]);
    }
}
