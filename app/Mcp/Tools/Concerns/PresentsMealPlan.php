<?php

namespace App\Mcp\Tools\Concerns;

use App\Enums\PrepKind;
use App\Models\MealPlanEntry;
use App\Support\PrepTask;

/**
 * How the tools show the meal plan to an assistant: a planned meal with what its recipe is
 * missing, and a prep task with the day to do it.
 */
trait PresentsMealPlan
{
    /**
     * @return array{entry_id: int, date: string, meal: string, name: string, recipe_id: int|null, variant: string|null, scale: float, note: string|null, made: bool, readiness: string|null, missing: string|null}
     */
    protected function presentPlanEntry(MealPlanEntry $entry): array
    {
        $shortfall = $entry->isToMake() ? $entry->shortfall() : null;

        return [
            'entry_id' => $entry->id,
            'date' => $entry->planned_on->toDateString(),
            'meal' => $entry->meal->value,
            'name' => $entry->title(),
            'recipe_id' => $entry->recipe_id,
            'variant' => $entry->recipeVariant()?->name,
            'scale' => $entry->scale,
            'note' => $entry->note,
            'made' => $entry->isMade(),
            'readiness' => $shortfall?->readiness()->value,
            'missing' => $shortfall?->describe() ?: null,
        ];
    }

    /**
     * @return array{on: string, due: string, overdue: bool, kind: string, task: string, detail: string|null, problem: string|null, done: bool, recipe_id: int|null, variant: string|null, for: array{entry_id: int, name: string, date: string, meal: string}}
     */
    protected function presentPrepTask(PrepTask $task): array
    {
        return [
            'on' => $task->on()->toDateString(),
            'due' => $task->due->toDateString(),
            'overdue' => $task->isOverdue(),
            'kind' => $task->kind->value,
            'task' => $task->task,
            'detail' => $task->detail,
            'problem' => $task->problem,
            'done' => $task->isDone,
            // The recipe to make a batch from, for something homemade.
            'recipe_id' => $task->kind === PrepKind::Make ? $task->ingredient?->made_from_recipe_id : null,
            'variant' => $task->kind === PrepKind::Make ? $task->ingredient?->made_from_variant : null,
            'for' => [
                'entry_id' => $task->entry->id,
                'name' => $task->entry->title(),
                'date' => $task->entry->planned_on->toDateString(),
                'meal' => $task->entry->meal->value,
            ],
        ];
    }
}
