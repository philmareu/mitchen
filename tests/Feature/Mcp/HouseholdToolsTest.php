<?php

use App\Mcp\Servers\MitchenServer;
use App\Mcp\Tools\GetHousehold;
use App\Mcp\Tools\UpdateHousehold;
use App\Models\Household;
use App\Models\User;

beforeEach(function () {
    // A Monday.
    $this->travelTo('2026-12-07 09:00');

    $this->cook = User::factory()->create();
});

it('gives a week like any other when nothing has been said', function () {
    MitchenServer::actingAs($this->cook)
        ->tool(GetHousehold::class)
        ->assertOk()
        ->assertStructuredContent([
            'notes' => null,
            'this_week' => ['budget' => 'normal', 'time' => 'normal', 'note' => null, 'set_on' => null, 'days_ago' => null, 'stale' => false],
        ]);

    expect(Household::query()->count())->toBe(0);
});

it('gives the notes and the week\'s setting, and says when it has gone stale', function () {
    Household::factory()->tightAndBusy('2026-11-25')->create(['notes' => 'Two of us.', 'week_note' => 'Out on Thursday.']);

    MitchenServer::actingAs($this->cook)
        ->tool(GetHousehold::class)
        ->assertOk()
        ->assertStructuredContent([
            'notes' => 'Two of us.',
            'this_week' => ['budget' => 'tight', 'time' => 'busy', 'note' => 'Out on Thursday.', 'set_on' => '2026-11-25', 'days_ago' => 12, 'stale' => true],
        ]);
});

it('changes only what it\'s given, and makes today the day the week was said', function () {
    Household::factory()->tightAndBusy('2026-11-25')->create(['notes' => 'Two of us.']);

    MitchenServer::actingAs($this->cook)
        ->tool(UpdateHousehold::class, ['notes' => "Two of us.\nThe kid is off mushrooms."])
        ->assertOk()
        ->assertStructuredContent([
            'notes' => "Two of us.\nThe kid is off mushrooms.",
            'this_week' => ['budget' => 'tight', 'time' => 'busy', 'note' => null, 'set_on' => '2026-11-25', 'days_ago' => 12, 'stale' => true],
        ]);

    MitchenServer::actingAs($this->cook)
        ->tool(UpdateHousehold::class, ['time' => 'project', 'week_note' => 'Sunday is free.'])
        ->assertOk()
        ->assertStructuredContent([
            'notes' => "Two of us.\nThe kid is off mushrooms.",
            'this_week' => ['budget' => 'tight', 'time' => 'project', 'note' => 'Sunday is free.', 'set_on' => '2026-12-07', 'days_ago' => 0, 'stale' => false],
        ]);

    MitchenServer::actingAs($this->cook)
        ->tool(UpdateHousehold::class, ['notes' => null, 'week_note' => null])
        ->assertOk()
        ->assertStructuredContent(['notes' => null, 'this_week' => ['budget' => 'tight', 'time' => 'project', 'note' => null, 'set_on' => '2026-12-07', 'days_ago' => 0, 'stale' => false]]);

    expect(Household::query()->count())->toBe(1);
});

it('saves nothing it can\'t use', function (array $arguments, string $error) {
    MitchenServer::actingAs($this->cook)
        ->tool(UpdateHousehold::class, $arguments)
        ->assertHasErrors([$error]);

    expect(Household::query()->count())->toBe(0);
})->with([
    'nothing to change' => [[], 'Nothing to change'],
    'a budget that isn\'t one' => [['budget' => 'broke'], 'budget'],
    'a time that isn\'t one' => [['time' => 'forever'], 'time'],
]);
