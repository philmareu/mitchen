<?php

namespace App\Actions;

use App\Enums\StockLevel;
use App\Models\InventoryItem;
use App\Support\Quantity;
use App\Support\UnreadableQuantity;

class CountInventoryItem
{
    public function __construct(private UseUpInventoryItem $useUp) {}

    /**
     * Record how much of an item is there now, from going through the kitchen. None left is
     * "used up": a core ingredient stays, marked out, for the restock list, and a one-off
     * is removed.
     *
     * @return bool Whether the item is still in the inventory.
     */
    public function handle(InventoryItem $item, Quantity $counted): bool
    {
        if ($counted->level === StockLevel::Out) {
            return $this->useUp->handle($item);
        }

        $item->update(['quantity' => $counted]);

        return true;
    }

    /**
     * What a typed count says is there. A bare number is that many of what the item is
     * counted in: "2" for a row that says "6 cans" is two cans.
     *
     * @throws UnreadableQuantity
     */
    public function read(InventoryItem $item, ?string $typed): Quantity
    {
        return Quantity::parse($typed, $item->countedIn());
    }

    /**
     * Whether recording this count would take the item out of the inventory, which is worth
     * asking about first.
     */
    public function removes(InventoryItem $item, Quantity $counted): bool
    {
        return $counted->level === StockLevel::Out && ! $item->ingredient->is_core;
    }
}
