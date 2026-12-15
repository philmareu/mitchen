@php
    use App\Filament\Resources\Recipes\Pages\ViewRecipe;
    use App\Filament\Resources\Recipes\RecipeResource;
    use Filament\Support\Icons\Heroicon;

    /** @var \App\Models\MealPlanEntry $entry */
    $shortfall = $entry->isToMake() ? $entry->shortfall() : null;
    $storeCost = $shortfall === null ? null : $entry->storeCost()->label();
    $madeAs = collect([$entry->recipeVariant()?->name, $entry->scale == 1 ? null : ViewRecipe::formatScale($entry->scale)])->filter()->join(' · ');
@endphp

<div class="mitchen-plan-entry" wire:key="entry-{{ $entry->id }}">
    <button
        type="button"
        class="mitchen-plan-title"
        wire:click="mountAction('editEntry', { entry: {{ $entry->id }} })"
    >
        {{ $entry->title() }}
    </button>

    @if ($madeAs !== '')
        <div class="mitchen-plan-muted">{{ $madeAs }}</div>
    @endif

    @if ($entry->savedMeal?->partsLabel() !== null)
        <div class="mitchen-plan-muted">{{ $entry->savedMeal->partsLabel() }}</div>
    @endif

    @if (! $entry->isMade() && $entry->timeLabel() !== null)
        <div class="mitchen-plan-muted">{{ $entry->timeLabel() }}</div>
    @endif

    @if ($entry->isMade())
        <x-filament::badge size="sm" color="success" :icon="Heroicon::OutlinedCheck">Made</x-filament::badge>
    @elseif ($shortfall !== null)
        <x-filament::badge size="sm" :color="$shortfall->readiness()->getColor()">
            {{ $shortfall->readiness()->getLabel() }}
        </x-filament::badge>

        @if ($shortfall->describe() !== '')
            <div class="mitchen-plan-muted">{{ $shortfall->describe() }}</div>
        @endif

        @if ($storeCost !== null)
            <div class="mitchen-plan-muted">At the store: {{ lcfirst($storeCost) }}</div>
        @endif
    @endif

    @if (filled($entry->note))
        <div class="mitchen-plan-muted">{{ $entry->note }}</div>
    @endif

    @if ($entry->recipe !== null || $entry->savedMeal !== null)
        <div class="mitchen-plan-links">
            @if ($entry->recipe !== null)
                <x-filament::link size="sm" color="gray" :href="RecipeResource::getUrl('view', ['record' => $entry->recipe])">
                    Recipe
                </x-filament::link>
            @endif

            @foreach ($entry->savedMeal?->recipes ?? [] as $part)
                @if ($part->recipe !== null)
                    <x-filament::link size="sm" color="gray" :href="RecipeResource::getUrl('view', ['record' => $part->recipe])">
                        {{ $part->recipe->name }}
                    </x-filament::link>
                @endif
            @endforeach

            @if (! $entry->isMade() && ! $entry->planned_on->isAfter(today()))
                <x-filament::link
                    tag="button"
                    size="sm"
                    wire:click="mountAction('madeIt', { entry: {{ $entry->id }} })"
                >
                    Made it
                </x-filament::link>
            @endif
        </div>
    @endif
</div>
