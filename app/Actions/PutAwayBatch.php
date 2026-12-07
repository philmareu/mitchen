<?php

namespace App\Actions;

use App\Enums\StorageLocation;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Support\Quantity;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class PutAwayBatch
{
    public function __construct(private RestockIngredient $restock) {}

    /**
     * A batch the cook made goes into the inventory, the way a shop does (RestockIngredient)
     * but with nothing bought: where it's kept unless told otherwise, and not ready until a day
     * when it has to sit first (pickles). It's in the kitchen now, so it comes off the shopping
     * list if the cook had put it there.
     */
    public function handle(Ingredient $ingredient, Quantity $quantity, ?StorageLocation $location = null, ?CarbonInterface $readyOn = null): InventoryItem
    {
        return DB::transaction(function () use ($ingredient, $quantity, $location, $readyOn): InventoryItem {
            $item = $this->restock->handle($ingredient, $quantity, $location ?? $ingredient->whereItGoes(), $readyOn);

            $ingredient->shoppingListItems()->delete();
            $ingredient->unsetRelation('inventoryItems');

            return $item;
        });
    }

    /**
     * "Put away Pickled red onions: 1 pint · Fridge, ready Thu, Dec 10": what the batch is now
     * in the inventory, which may be more than it made (added to what was there).
     */
    public static function describe(Ingredient $ingredient, InventoryItem $item): string
    {
        return collect([
            "Put away {$ingredient->name}: ".($item->quantity->format() ?: 'some').' · '.$item->location->getLabel(),
            $item->ripeningUntil() === null ? null : 'ready '.$item->ripeningUntil()->format('D, M j'),
        ])->filter()->join(', ');
    }
}
