<?php

namespace App\Mcp\Tools;

use App\Actions\AddToShoppingList as AddToList;
use App\Enums\Meal;
use App\Mcp\Tools\Concerns\PresentsMealPlan;
use App\Models\MealPlanEntry;
use App\Support\PrepPlan;
use App\Support\PrepTask;
use App\Support\StoreCost;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description(<<<'TEXT'
    The meal plan for a run of days (a week from today unless you say): each day's breakfast, lunch and dinner with what's planned, one of the cook's meals (saved_meal_id, with what it's made of in parts), a recipe or just words ("Leftovers"), and which of the three are still open (open). It's an outline, not a schedule: an open meal is fine. other is anything else planned that day (a snack, a batch of pickles).

    Each planned recipe or saved meal says how close the kitchen is to making it (readiness, missing). prep is the work the planned meals need ahead of time and the day to do it (on): thaw (take it out of the freezer), buy (something that takes days to get or ripen), make (a batch of something homemade the meal is out of, with the recipe_id and variant to make it from: planning that batch in time with plan-meals, meal other, takes the task's place), ripen (wait on what's ripening) and do_ahead (the recipe's own tasks: brine, marinate). overdue ones should have been done before today; problem says when it can't be ready in time. to_buy is what the planned meals are missing that isn't on the shopping list yet (add-to-shopping-list). store_cost is about what a planned meal still takes at the store, and at the top what all of them do together, each ingredient counted once: about, in dollars, going by what each cost the last time it was bought and counting whole packs, and no_price_for, the ones never bought with a price. It's a rough figure, so say "about".
    TEXT)]
#[IsReadOnly]
class GetMealPlan extends Tool
{
    use PresentsMealPlan;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request, AddToList $shopping): ResponseFactory
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'days' => ['nullable', 'integer', 'min:1', 'max:31'],
        ]);

        $from = isset($validated['from']) ? CarbonImmutable::createFromFormat('!Y-m-d', $validated['from']) : CarbonImmutable::today();
        $to = $from->addDays((int) ($validated['days'] ?? 7) - 1);

        $entries = MealPlanEntry::query()->between($from, $to)->withKitchen()->inOrder()->get();

        $days = [];

        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $planned = $entries
                ->filter(fn (MealPlanEntry $entry): bool => $entry->planned_on->isSameDay($day))
                ->groupBy(fn (MealPlanEntry $entry): string => $entry->meal->value);

            $days[] = [
                'date' => $day->toDateString(),
                'day' => $day->format('l'),
                ...collect(Meal::cases())->mapWithKeys(fn (Meal $meal): array => [
                    $meal->value => $planned->get($meal->value, collect())->map($this->presentPlanEntry(...))->values()->all(),
                ])->all(),
                'open' => collect(Meal::core())
                    ->reject(fn (Meal $meal): bool => $planned->has($meal->value))
                    ->map(fn (Meal $meal): string => $meal->value)
                    ->values()
                    ->all(),
            ];
        }

        return Response::structured([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $days,
            'prep' => PrepPlan::between($from, $to)->map(fn (PrepTask $task): array => $this->presentPrepTask($task))->all(),
            'to_buy' => $shopping->planNeeds($entries)
                ->map(fn (array $need): array => ['name' => $need['name'], 'quantity' => $need['quantity'], 'for' => $need['for']])
                ->values()
                ->all(),
            'store_cost' => StoreCost::forEntries($entries)->toArray(),
        ]);
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()
                ->format('date')
                ->description('The first day. Today when left out.'),
            'days' => $schema->integer()
                ->min(1)
                ->max(31)
                ->default(7)
                ->description('How many days.'),
        ];
    }
}
