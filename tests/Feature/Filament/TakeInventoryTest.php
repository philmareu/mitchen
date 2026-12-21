<?php

use App\Enums\IngredientCategory;
use App\Enums\StockLevel;
use App\Enums\StorageLocation;
use App\Filament\Resources\InventoryItems\InventoryItemResource;
use App\Filament\Resources\InventoryItems\Pages\ManageInventoryItems;
use App\Filament\Resources\InventoryItems\Pages\TakeInventory;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

beforeEach(fn () => actingAsCook());

/**
 * Some of an ingredient kept in one place: a one-off from the canned aisle unless told otherwise.
 *
 * @param  array<string, mixed>  $ingredient
 */
function shelved(string $name, string $quantity, StorageLocation $where = StorageLocation::Pantry, array $ingredient = []): InventoryItem
{
    return InventoryItem::factory()
        ->for(Ingredient::factory()->create(['name' => $name, 'category' => IngredientCategory::CannedAndJarred, ...$ingredient]))
        ->quantity($quantity)
        ->create(['location' => $where]);
}

it('shows the first place with anything in it, by aisle and then by name', function () {
    shelved('Milk', '1 gallon', StorageLocation::Fridge);
    shelved('Diced tomatoes', '6 cans');
    shelved('Black beans', '2 cans');
    shelved('Rice', 'low', ingredient: ['category' => IngredientCategory::GrainsAndPasta]);

    $this->get(InventoryItemResource::getUrl('count'))
        ->assertOk()
        ->assertSeeInOrder(['Pantry', 'Fridge', 'Grains & pasta', 'Rice', 'Canned & jarred', 'Black beans', 'Diced tomatoes'])
        ->assertDontSee('Milk');
});

it('says so when nothing is kept in a place yet', function () {
    $this->get(InventoryItemResource::getUrl('count'))
        ->assertOk()
        ->assertSee('Nothing is kept in the pantry yet');
});

it('sends guests to the login page', function () {
    auth()->logout();

    $this->get(InventoryItemResource::getUrl('count'))->assertRedirect('/login');
});

it('is opened from the inventory page', function () {
    livewire(ManageInventoryItems::class)
        ->assertActionHasUrl('takeInventory', InventoryItemResource::getUrl('count'));
});

it('goes through one place at a time', function () {
    shelved('Black beans', '2 cans');
    shelved('Milk', '1 gallon', StorageLocation::Fridge);

    livewire(TakeInventory::class)
        ->assertSee('Black beans')
        ->assertDontSee('Milk')
        ->set('location', 'fridge')
        ->assertSee('Milk')
        ->assertDontSee('Black beans');
});

it('records a typed count, reading a bare number in the row\'s unit', function () {
    $tomatoes = shelved('Diced tomatoes', '6 cans');

    livewire(TakeInventory::class)
        ->assertSet("counts.{$tomatoes->id}", '6 cans')
        ->set("counts.{$tomatoes->id}", '2')
        ->assertHasNoErrors()
        ->assertSet("counts.{$tomatoes->id}", '2 cans')
        ->assertSee('Was 6 cans');

    expect($tomatoes->fresh()->quantity->format())->toBe('2 cans');
});

it('says why a count couldn\'t be read, saves nothing and keeps what was typed', function () {
    $tomatoes = shelved('Diced tomatoes', '6 cans');

    livewire(TakeInventory::class)
        ->set("counts.{$tomatoes->id}", '2 sleeves')
        ->assertHasErrors("counts.{$tomatoes->id}")
        ->assertSee('"sleeves" isn\'t a unit Mitchen knows.')
        ->assertSet("counts.{$tomatoes->id}", '2 sleeves')
        ->set("counts.{$tomatoes->id}", '2 jars')
        ->assertHasNoErrors();

    expect($tomatoes->fresh()->quantity->format())->toBe('2 jars');
});

it('steps something counted up and down by one', function () {
    $tomatoes = shelved('Diced tomatoes', '6 cans');

    livewire(TakeInventory::class)
        ->call('step', $tomatoes->id, 1)
        ->assertSet("counts.{$tomatoes->id}", '7 cans')
        ->call('step', $tomatoes->id, -1)
        ->call('step', $tomatoes->id, -1)
        ->assertSet("counts.{$tomatoes->id}", '5 cans');

    expect($tomatoes->fresh()->quantity->format())->toBe('5 cans');
});

it('marks a level in one tap', function () {
    $oil = shelved('Olive oil', '1 bottle');

    livewire(TakeInventory::class)
        ->call('mark', $oil->id, 'half')
        ->assertSet("counts.{$oil->id}", 'About half');

    expect($oil->fresh()->stock_level)->toBe(StockLevel::Half);
});

it('marks a core ingredient out with its last one, for the restock list', function () {
    $tomatoes = shelved('Diced tomatoes', '1 can', ingredient: ['is_core' => true]);

    livewire(TakeInventory::class)
        ->call('step', $tomatoes->id, -1)
        ->assertActionNotMounted('useUp')
        ->assertSet("counts.{$tomatoes->id}", 'Out');

    expect($tomatoes->fresh()->stock_level)->toBe(StockLevel::Out)
        ->and(Ingredient::needsRestock()->pluck('id')->all())->toBe([$tomatoes->ingredient_id]);
});

it('asks before none left of a one-off takes it out of the inventory', function () {
    $fishSauce = shelved('Fish sauce', '1 bottle');

    $page = livewire(TakeInventory::class)
        ->set("counts.{$fishSauce->id}", '0')
        ->assertActionMounted(TestAction::make('useUp')->arguments(['item' => $fishSauce->id]));

    $this->assertModelExists($fishSauce);

    $page->callMountedAction()
        ->assertNotified('Fish sauce removed from inventory')
        ->assertDontSee('Fish sauce');

    $this->assertModelMissing($fishSauce);
});

it('puts the row back when the cook says it isn\'t used up after all', function () {
    $fishSauce = shelved('Fish sauce', '1 bottle');

    livewire(TakeInventory::class)
        ->call('mark', $fishSauce->id, 'out')
        ->call('unmountAction')
        ->assertSet("counts.{$fishSauce->id}", '1 bottle')
        ->assertSet('was', []);

    expect($fishSauce->fresh()->quantity->format())->toBe('1 bottle');
});

it('undoes a row back to what it said when the page was opened', function () {
    $tomatoes = shelved('Diced tomatoes', '6 cans');

    livewire(TakeInventory::class)
        ->call('mark', $tomatoes->id, 'low')
        ->call('mark', $tomatoes->id, 'half')
        ->assertSee('Was 6 cans')
        ->call('undo', $tomatoes->id)
        ->assertSet("counts.{$tomatoes->id}", '6 cans')
        ->assertSet('was', [])
        ->assertDontSee('Was 6 cans');

    expect($tomatoes->fresh()->quantity->format())->toBe('6 cans');
});

it('adds something that wasn\'t listed to the place being gone through', function () {
    shelved('Milk', '1 gallon', StorageLocation::Fridge);
    $butter = Ingredient::factory()->create(['name' => 'Butter']);

    livewire(TakeInventory::class)
        ->mountAction('create')
        ->assertSchemaStateSet(['location' => StorageLocation::Fridge])
        ->setActionData(['ingredient_id' => $butter->id, 'quantity' => '2 sticks'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertSee('Butter');

    expect($butter->inventoryItems()->sole())
        ->location->toBe(StorageLocation::Fridge)
        ->quantity->format()->toBe('2 sticks');
});

it('escapes a name in its row and in the notification', function () {
    $item = shelved('<b>Fish</b> sauce', '1 bottle');

    livewire(TakeInventory::class)
        ->assertSee('<b>Fish</b> sauce')
        ->assertDontSee('<b>Fish</b> sauce', escape: false)
        ->call('mark', $item->id, 'out')
        ->callMountedAction()
        ->assertNotified('&lt;b&gt;Fish&lt;/b&gt; sauce removed from inventory');
});
