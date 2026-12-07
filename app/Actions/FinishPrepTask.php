<?php

namespace App\Actions;

use App\Enums\PrepKind;
use App\Enums\StorageLocation;
use App\Models\InventoryItem;
use App\Support\PrepPlan;
use App\Support\PrepTask;

/**
 * Ticks a prep task off by making it true in the kitchen: what was thawing moves from the
 * freezer to the fridge, what was ripening is ready, and one of the recipe's own tasks (brine,
 * marinate) is remembered on the meal plan entry. Buying and making aren't ticked off here:
 * they're done once the inventory has it.
 */
class FinishPrepTask
{
    /**
     * @return string|null What changed, to tell the cook; null when the task can't be ticked off.
     */
    public function handle(PrepTask $task): ?string
    {
        return match ($task->kind) {
            PrepKind::Thaw => $this->thaw($task),
            PrepKind::Ripen => $this->ripen($task),
            PrepKind::DoAhead => $this->doAhead($task, done: true),
            default => null,
        };
    }

    /**
     * Untick one of the recipe's own tasks. Thawing and ripening are undone in the inventory.
     */
    public function undo(PrepTask $task): ?string
    {
        return $task->kind === PrepKind::DoAhead ? $this->doAhead($task, done: false) : null;
    }

    /**
     * The pack to use first comes out; any others stay frozen.
     */
    private function thaw(PrepTask $task): ?string
    {
        $item = $task->ingredient === null ? null : PrepPlan::onlyFrozen($task->ingredient)?->first();

        if ($item === null) {
            return null;
        }

        $item->update(['location' => StorageLocation::Fridge]);

        return "Moved {$task->ingredient->name}".(($quantity = $item->quantity->format()) === '' ? '' : " ({$quantity})").' to the fridge';
    }

    private function ripen(PrepTask $task): ?string
    {
        $ripening = $task->ingredient?->inventoryItems->filter(fn (InventoryItem $item): bool => $item->isRipening());

        if ($ripening === null || $ripening->isEmpty()) {
            return null;
        }

        $ripening->each(fn (InventoryItem $item) => $item->update(['ready_on' => null]));

        return "{$task->ingredient->name} marked as ready";
    }

    private function doAhead(PrepTask $task, bool $done): string
    {
        $task->entry->markPrepDone($task->task, $done);

        return $done ? 'Done: '.$task->task : 'Not done yet: '.$task->task;
    }
}
