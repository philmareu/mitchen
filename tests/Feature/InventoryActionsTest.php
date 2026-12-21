<?php

use App\Actions\CountInventoryItem;
use App\Actions\RestockIngredient;
use App\Actions\UseUpInventoryItem;
use App\Enums\StockLevel;
use App\Enums\StorageLocation;
use App\Enums\Unit;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Support\Quantity;

it('keeps a used-up core ingredient as out so it can be restocked', function () {
    $item = InventoryItem::factory()
        ->for(Ingredient::factory()->core())
        ->quantity('half a jar')
        ->create();

    $kept = app(UseUpInventoryItem::class)->handle($item);

    expect($kept)->toBeTrue()
        ->and($item->fresh()->stock_level)->toBe(StockLevel::Out)
        ->and(Ingredient::needsRestock()->pluck('id')->all())->toBe([$item->ingredient_id]);
});

it('removes a used-up one-off ingredient', function () {
    $item = InventoryItem::factory()->quantity('1 bunch')->create();

    $kept = app(UseUpInventoryItem::class)->handle($item);

    expect($kept)->toBeFalse()
        ->and($item->exists)->toBeFalse()
        ->and(Ingredient::needsRestock()->count())->toBe(0);
});

it('restocks over a low item in the same place', function () {
    $ingredient = Ingredient::factory()->core()->create();
    $low = $ingredient->inventoryItems()->create(['location' => StorageLocation::Pantry, 'quantity' => 'low']);

    $item = app(RestockIngredient::class)->handle($ingredient, Quantity::of(1, Unit::Bottle), StorageLocation::Pantry);

    expect($item->is($low))->toBeTrue()
        ->and($ingredient->inventoryItems()->count())->toBe(1)
        ->and((string) $item->fresh()->quantity)->toBe('1 bottle');
});

it('restocks somewhere new and clears out-of-stock placeholders', function () {
    $ingredient = Ingredient::factory()->core()->create();
    $ingredient->inventoryItems()->create(['location' => StorageLocation::Fridge, 'quantity' => 'out']);
    $low = $ingredient->inventoryItems()->create(['location' => StorageLocation::Counter, 'quantity' => 'low']);

    $item = app(RestockIngredient::class)->handle($ingredient, Quantity::parse('2 bottles'), StorageLocation::Pantry);

    expect($ingredient->inventoryItems()->pluck('id')->all())->toEqualCanonicalizing([$low->id, $item->id])
        ->and($item->location)->toBe(StorageLocation::Pantry)
        ->and($ingredient->fresh()->needsRestocking())->toBeFalse();
});

it('reads a bare number as that many of what the item is counted in', function (string $onHand, array $ingredient, string $typed, string $expected) {
    $item = InventoryItem::factory()
        ->for(Ingredient::factory()->core()->create($ingredient))
        ->quantity($onHand)
        ->create();

    expect(app(CountInventoryItem::class)->read($item, $typed)->format())->toBe($expected);
})->with([
    'the unit it has' => ['6 cans', [], '2', '2 cans'],
    'the unit it has, not the one it\'s stocked in' => ['2 lb', ['stock_target' => '3 bags'], '5', '5 lb'],
    'a plain count stays one' => ['12', ['stock_target' => '2 cartons'], '6', '6'],
    'out: the unit it\'s stocked up to' => ['out', ['stock_target' => '6 cans', 'restock_point' => '1 jar'], '2', '2 cans'],
    'low: the unit it\'s restocked at' => ['low', ['restock_point' => '1 jar'], '3', '3 jars'],
    'out, with neither: a plain count' => ['out', [], '3', '3'],
    'what\'s typed with a unit wins' => ['6 cans', [], 'half a jar', '½ jar'],
]);

it('records what a count found', function () {
    $item = InventoryItem::factory()->quantity('6 cans')->create();

    $kept = app(CountInventoryItem::class)->handle($item, Quantity::of(2, Unit::Can));

    expect($kept)->toBeTrue()
        ->and($item->fresh()->quantity->format())->toBe('2 cans');
});

it('counts none left as used up: a core ingredient stays out and a one-off is removed', function () {
    $rice = InventoryItem::factory()->for(Ingredient::factory()->core())->quantity('2 lb')->create();
    $basil = InventoryItem::factory()->quantity('1 bunch')->create();
    $count = app(CountInventoryItem::class);
    $none = Quantity::level(StockLevel::Out);

    expect($count->removes($rice, $none))->toBeFalse()
        ->and($count->removes($basil, $none))->toBeTrue()
        ->and($count->removes($basil, Quantity::level(StockLevel::Low)))->toBeFalse()
        ->and($count->handle($rice, $none))->toBeTrue()
        ->and($count->handle($basil, $none))->toBeFalse()
        ->and($rice->fresh()->stock_level)->toBe(StockLevel::Out)
        ->and($basil->fresh())->toBeNull();
});
