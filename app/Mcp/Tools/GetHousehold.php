<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\PresentsHousehold;
use App\Models\Household;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description(<<<'TEXT'
    Who the kitchen cooks for and how this week is. Read it before suggesting what to cook or planning meals.

    notes is who eats here and what they like, in the cook's words ("Two of us. The kid likes potatoes now and won't eat mushrooms."). this_week is the room there is this week: budget (tight: cook from what's here and buy as little as possible; normal; splurge: a nicer cut or a special ingredient is fine), time (busy: quick, basic meals with little to do ahead; normal; project: something from scratch or more involved is welcome) and a note about the week. set_on is the day the cook last said so and days_ago how long ago that was (null when they never have): when stale is true it was more than a week ago, so ask whether it still holds before leaning on it.

    Mitchen's own lists don't sort by any of this: the weighing is yours. A tight week leans on what's ready and on a low store_cost; a busy week on few hands_on_minutes and little prep ahead.
    TEXT)]
#[IsReadOnly]
class GetHousehold extends Tool
{
    use PresentsHousehold;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): ResponseFactory
    {
        return Response::structured($this->presentHousehold(Household::current()));
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
