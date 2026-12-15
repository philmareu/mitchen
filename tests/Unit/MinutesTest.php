<?php

use App\Support\Minutes;

it('says a time the way a recipe card does', function (?int $minutes, ?string $said) {
    expect(Minutes::format($minutes))->toBe($said);
})->with([
    [25, '25 min'],
    [60, '1 hr'],
    [70, '1 hr 10 min'],
    [480, '8 hr'],
    [0, null],
    [null, null],
]);

it('says hands-on and total time in a line', function (?int $handsOn, ?int $total, ?string $said) {
    expect(Minutes::describe($handsOn, $total))->toBe($said);
})->with([
    'both' => [25, 70, '25 min hands-on · 1 hr 10 min total'],
    'only hands-on' => [25, null, '25 min hands-on'],
    'only total' => [null, 480, '8 hr total'],
    'the same for both' => [20, 20, '20 min'],
    'neither' => [null, null, null],
]);

it('puts the total under the hands-on time for a table, when they differ', function () {
    expect(Minutes::lines(25, 70))->toBe(['25 min hands-on', '1 hr 10 min total'])
        ->and(Minutes::lines(20, 20))->toBe(['20 min', null])
        ->and(Minutes::lines(null, 480))->toBe(['8 hr total', null])
        ->and(Minutes::lines(null, null))->toBe([null, null]);
});
