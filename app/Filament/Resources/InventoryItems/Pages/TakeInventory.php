<?php

namespace App\Filament\Resources\InventoryItems\Pages;

use App\Actions\CountInventoryItem;
use App\Enums\IngredientCategory;
use App\Enums\StockLevel;
use App\Enums\StorageLocation;
use App\Filament\Resources\InventoryItems\InventoryItemResource;
use App\Models\InventoryItem;
use App\Support\Quantity;
use App\Support\UnreadableQuantity;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Livewire\Attributes\Url;

/**
 * Going through the kitchen to bring the inventory up to date: one place at a time, a row for
 * each item, changed where it is without opening anything. A row takes whatever kind of
 * quantity fits: a level in one tap (full, half, low, out), one more or fewer of something
 * that's counted (cans, jars, eggs), or what's there typed out ("3 oz", "half a bag"). A bare
 * number keeps the row's unit, so "2" for "6 cans" is two cans.
 */
class TakeInventory extends Page
{
    protected static string $resource = InventoryItemResource::class;

    protected static ?string $title = 'Take inventory';

    protected static ?string $breadcrumb = 'Take inventory';

    protected string $view = 'filament.pages.take-inventory';

    /**
     * The place being gone through; the first one with anything in it when it's not set.
     */
    #[Url]
    public ?string $location = null;

    /**
     * What each row's box says, by item id: how much there is, or what was typed when it
     * couldn't be read.
     *
     * @var array<int, string>
     */
    public array $counts = [];

    /**
     * What the rows changed on this visit said before, by item id, so a slip can be undone.
     *
     * @var array<int, string>
     */
    public array $was = [];

    public function getSubheading(): string
    {
        return 'Tap a level, use − and + for things you count, or type what\'s there: "2", "3 oz", "half a bag".';
    }

    public function shownLocation(): StorageLocation
    {
        return StorageLocation::tryFrom((string) $this->location)
            ?? collect(StorageLocation::cases())->first(fn (StorageLocation $location): bool => $this->inEach()->has($location->value))
            ?? StorageLocation::Pantry;
    }

    /**
     * What couldn't be read in one place isn't shown in the next.
     */
    public function updatedLocation(): void
    {
        $this->resetErrorBag();
    }

    /**
     * A row's box was changed: what was typed is what's there now.
     */
    public function updatedCounts(mixed $typed, string $key): void
    {
        $item = $this->item($key);

        if ($item === null) {
            return;
        }

        try {
            $counted = $this->counting()->read($item, is_string($typed) ? $typed : null);
        } catch (UnreadableQuantity $exception) {
            $this->addError("counts.{$item->id}", $exception->getMessage());

            return;
        }

        $this->record($item, $counted);
    }

    /**
     * One more or one fewer of something that's counted.
     */
    public function step(int $id, int $by): void
    {
        $item = $this->item($id);

        if ($item !== null) {
            $this->record($item, $item->quantity->stepped($by <=> 0));
        }
    }

    /**
     * A level instead of an amount: about this much is left.
     */
    public function mark(int $id, string $level): void
    {
        $item = $this->item($id);
        $level = StockLevel::tryFrom($level);

        if ($item !== null && $level !== null) {
            $this->record($item, Quantity::level($level));
        }
    }

    /**
     * Back to what the row said when the page was opened.
     */
    public function undo(int $id): void
    {
        $was = $this->was[$id] ?? null;
        $item = $this->item($id);

        if ($item !== null && $was !== null) {
            $this->record($item, Quantity::parse($was));
        }
    }

    /**
     * None left of a one-off takes it out of the inventory, so it's asked about first.
     */
    public function useUpAction(): Action
    {
        return Action::make('useUp')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Used up the '.($this->item($arguments['item'] ?? null)?->ingredient->name ?? 'last of it').'?')
            ->modalDescription('It isn\'t a core ingredient, so it will be removed from your inventory.')
            ->modalSubmitActionLabel('Used up')
            ->action(function (array $arguments): void {
                $item = $this->item($arguments['item'] ?? null);

                if ($item === null) {
                    return;
                }

                // Notifications render HTML, and a name can be anything an assistant copied from a web page.
                $name = e($item->ingredient->name);
                $kept = $this->counting()->handle($item, Quantity::level(StockLevel::Out));

                unset($this->was[$item->id]);

                Notification::make()
                    ->title($kept ? "{$name} is on the restock list" : "{$name} removed from inventory")
                    ->success()
                    ->send();
            });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $shown = $this->shownLocation();
        $items = $this->itemsIn($shown);

        // The boxes say what's there now, except where what was typed couldn't be read.
        $this->counts = $items
            ->mapWithKeys(fn (InventoryItem $item): array => [
                $item->id => $this->getErrorBag()->has("counts.{$item->id}")
                    ? (string) ($this->counts[$item->id] ?? '')
                    : $item->quantity->format(),
            ])
            ->all();

        $inEach = $this->inEach();

        // Not named `location`: the view gets the page's public properties under their own names.
        return [
            'shown' => $shown,
            'places' => collect(StorageLocation::cases())
                ->filter(fn (StorageLocation $place): bool => $place === $shown || $inEach->has($place->value))
                ->map(fn (StorageLocation $place): array => ['location' => $place, 'items' => $inEach->get($place->value, 0)])
                ->values(),
            'aisles' => $items->groupBy(fn (InventoryItem $item): string => ($item->ingredient->category ?? IngredientCategory::Other)->getLabel()),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Add to inventory')
                ->modalHeading('Add to inventory')
                ->schema(fn (Schema $schema): Schema => InventoryItemResource::form($schema->columns(2)))
                ->fillForm(fn (): array => ['location' => $this->shownLocation()]),
        ];
    }

    /**
     * Record what a row now says, remembering what it said before this visit. None left of a
     * one-off is asked about instead.
     */
    private function record(InventoryItem $item, Quantity $counted): void
    {
        $this->resetErrorBag("counts.{$item->id}");

        if ($this->counting()->removes($item, $counted)) {
            $this->mountAction('useUp', ['item' => $item->id]);

            return;
        }

        $was = $this->was[$item->id] ?? $item->quantity->format();

        $this->counting()->handle($item, $counted);

        if ($was === $counted->format()) {
            unset($this->was[$item->id]);
        } else {
            $this->was[$item->id] = $was;
        }
    }

    /**
     * A place's items in the order they're gone through: by aisle, then by name.
     *
     * @return Collection<int, InventoryItem>
     */
    private function itemsIn(StorageLocation $location): Collection
    {
        $aisles = array_flip(array_column(IngredientCategory::cases(), 'value'));

        return InventoryItem::query()
            ->with('ingredient')
            ->where('location', $location)
            ->get()
            ->sortBy([
                fn (InventoryItem $a, InventoryItem $b): int => $aisles[($a->ingredient->category ?? IngredientCategory::Other)->value] <=> $aisles[($b->ingredient->category ?? IngredientCategory::Other)->value],
                fn (InventoryItem $a, InventoryItem $b): int => strnatcasecmp($a->ingredient->name, $b->ingredient->name),
                fn (InventoryItem $a, InventoryItem $b): int => $a->id <=> $b->id,
            ])
            ->values();
    }

    /**
     * How many items each place has, by the place's value; a place with none isn't in it.
     *
     * @return BaseCollection<string, int>
     */
    private function inEach(): BaseCollection
    {
        return InventoryItem::query()
            ->toBase()
            ->selectRaw('location, count(*) as items')
            ->groupBy('location')
            ->pluck('items', 'location')
            ->map(fn (mixed $items): int => (int) $items);
    }

    private function item(mixed $id): ?InventoryItem
    {
        return is_numeric($id) ? InventoryItem::query()->with('ingredient')->find((int) $id) : null;
    }

    private function counting(): CountInventoryItem
    {
        return app(CountInventoryItem::class);
    }
}
