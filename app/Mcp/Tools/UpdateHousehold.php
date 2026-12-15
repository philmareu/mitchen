<?php

namespace App\Mcp\Tools;

use App\Actions\UpdateHousehold as UpdateHouseholdAction;
use App\Enums\Budget;
use App\Enums\TimeToCook;
use App\Mcp\Tools\Concerns\PresentsHousehold;
use App\Models\Household;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(<<<'TEXT'
    Change what's known about the household, only what's passed. Use it when the cook says how this week is ("money's tight this week", "I've got time on Sunday") or tells you something lasting about who eats here and what they like ("she's off mushrooms"). Say what you saved.

    notes replaces the whole text: read get-household first and send the notes back with the change worked in, in the cook's words, so nothing they wrote is lost. Keep it to what holds from week to week; what's only true this week goes in week_note. Saying anything about the week (budget, time or week_note), even the same as before, makes today the day it was said, so confirming a stale setting is done by sending it again.
    TEXT)]
class UpdateHousehold extends Tool
{
    use PresentsHousehold;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request, UpdateHouseholdAction $update): Response|ResponseFactory
    {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:'.Household::MAX_NOTES],
            'budget' => ['nullable', Rule::enum(Budget::class)],
            'time' => ['nullable', Rule::enum(TimeToCook::class)],
            'week_note' => ['nullable', 'string', 'max:2000'],
        ]);

        if (array_intersect(['notes', 'budget', 'time', 'week_note'], array_keys($validated)) === []) {
            return Response::error('Nothing to change: pass notes, budget, time or week_note.');
        }

        return Response::structured($this->presentHousehold($update->handle([
            ...array_key_exists('notes', $validated) ? ['notes' => $validated['notes']] : [],
            ...isset($validated['budget']) ? ['week_budget' => Budget::from($validated['budget'])] : [],
            ...isset($validated['time']) ? ['week_time' => TimeToCook::from($validated['time'])] : [],
            ...array_key_exists('week_note', $validated) ? ['week_note' => $validated['week_note']] : [],
        ])));
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'notes' => $schema->string()
                ->nullable()
                ->description('Who eats here and what they like, the whole text. null clears it.'),
            'budget' => $schema->string()
                ->enum(Budget::class)
                ->description('The room for spending this week: tight, normal or splurge.'),
            'time' => $schema->string()
                ->enum(TimeToCook::class)
                ->description('The time there is to cook this week: busy, normal or project.'),
            'week_note' => $schema->string()
                ->nullable()
                ->description('Anything else about this week ("Friends over Saturday", "out on Thursday"). null clears it.'),
        ];
    }
}
