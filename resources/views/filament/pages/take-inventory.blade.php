@php
    use App\Enums\StockLevel;
    use Filament\Support\Enums\IconSize;
    use Filament\Support\Icons\Heroicon;
    use Illuminate\Support\Str;
@endphp

<x-filament-panels::page>
    {{-- Plain CSS with Filament's color variables: there's no custom theme, so Tailwind classes here wouldn't be compiled. --}}
    <style>
        .mitchen-count-aisle {
            margin: 1.25rem 0 0.25rem;
            font-size: 0.75rem;
            font-weight: 600;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            color: var(--gray-500);
        }

        .dark .mitchen-count-aisle {
            color: var(--gray-400);
        }

        .mitchen-count-aisle:first-child {
            margin-top: 0;
        }

        .mitchen-count-row {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            align-items: center;
            gap: 0.5rem 1.5rem;
            padding: 0.625rem 0;
            border-top: 1px solid var(--gray-200);
        }

        .dark .mitchen-count-row {
            border-top-color: rgb(255 255 255 / 0.1);
        }

        .mitchen-count-name {
            display: flex;
            flex-direction: column;
            min-width: 0;
            font-size: 0.875rem;
            line-height: 1.25rem;
        }

        .mitchen-count-name strong {
            font-weight: 600;
            overflow-wrap: anywhere;
        }

        .mitchen-count-core {
            display: inline;
            margin-left: 0.125rem;
            vertical-align: -0.1875rem;
            color: var(--primary-500);
        }

        .mitchen-count-muted {
            font-size: 0.8125rem;
            color: var(--gray-500);
            overflow-wrap: anywhere;
        }

        .dark .mitchen-count-muted {
            color: var(--gray-400);
        }

        .mitchen-count-warning {
            color: var(--warning-600);
        }

        .dark .mitchen-count-warning {
            color: var(--warning-400);
        }

        .mitchen-count-danger {
            font-size: 0.8125rem;
            color: var(--danger-600);
        }

        .dark .mitchen-count-danger {
            color: var(--danger-400);
        }

        .mitchen-count-controls {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: flex-end;
            gap: 0.5rem 1rem;
        }

        /* The − and + columns are kept when a row has none, so the boxes line up. */
        .mitchen-count-amount {
            display: grid;
            grid-template-columns: 2.25rem 8.5rem 2.25rem;
            align-items: center;
            justify-items: center;
            gap: 0.25rem;
        }

        .mitchen-count-amount .fi-input-wrp {
            width: 100%;
        }

        .mitchen-count-problem {
            grid-column: 1 / -1;
            text-align: right;
        }

        /* On a phone a row is two lines: the name beside the box, with the levels under the box. */
        @media (max-width: 48rem) {
            .mitchen-count-row {
                align-items: start;
                gap: 0.5rem 0.75rem;
            }

            .mitchen-count-controls {
                flex-direction: column;
                align-items: flex-end;
            }

            .mitchen-count-amount {
                grid-template-columns: 2.25rem 7rem 2.25rem;
            }
        }
    </style>

    <x-filament::tabs label="Places">
        @foreach ($places as $place)
            <x-filament::tabs.item
                wire:key="place-{{ $place['location']->value }}"
                :active="$place['location'] === $shown"
                :badge="$place['items']"
                :icon="$place['location']->getIcon()"
                wire:click="$set('location', '{{ $place['location']->value }}')"
            >
                {{ $place['location']->getLabel() }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    <x-filament::section>
        @if ($aisles->isEmpty())
            <div class="mitchen-count-muted">
                Nothing is kept in the {{ mb_strtolower($shown->getLabel()) }} yet. Add what's there, or tell your assistant what you have.
            </div>
        @endif

        @foreach ($aisles as $aisle => $items)
            <div class="mitchen-count-aisle" wire:key="aisle-{{ Str::slug($aisle) }}">{{ $aisle }}</div>

            @foreach ($items as $item)
                @php
                    $isCount = $item->quantity->isCount();
                    $before = $was[$item->id] ?? null;
                    $problem = $errors->first('counts.'.$item->id);
                @endphp

                <div class="mitchen-count-row" wire:key="item-{{ $item->id }}">
                    <div class="mitchen-count-name">
                        <strong>
                            {{ $item->ingredient->name }}

                            @if ($item->ingredient->is_core)
                                <x-filament::icon
                                    :icon="Heroicon::Star"
                                    :size="IconSize::Small"
                                    class="mitchen-count-core"
                                    aria-label="Core ingredient"
                                />
                            @endif
                        </strong>

                        @if ($item->expires_on !== null)
                            <span @class([
                                'mitchen-count-muted',
                                'mitchen-count-danger' => $item->expires_on->lt(today()),
                                'mitchen-count-warning' => $item->expires_on->gte(today()) && $item->expires_on->lte(today()->addDays(3)),
                            ])>
                                Use by {{ $item->expires_on->format('M j') }}
                            </span>
                        @endif

                        @if ($item->isRipening())
                            <span class="mitchen-count-muted">Ripening, ready {{ $item->ripeningUntil()->format('M j') }}</span>
                        @endif

                        @if (filled($item->notes))
                            <span class="mitchen-count-muted">{{ $item->notes }}</span>
                        @endif

                        @if ($before !== null)
                            <span class="mitchen-count-muted">
                                {{ $before === '' ? 'Had no amount' : 'Was '.Str::lcfirst($before) }} ·
                                <x-filament::link tag="button" size="sm" wire:click="undo({{ $item->id }})">Undo</x-filament::link>
                            </span>
                        @endif
                    </div>

                    <div class="mitchen-count-controls">
                        <div class="mitchen-count-amount">
                            <span>
                                @if ($isCount)
                                    <x-filament::icon-button
                                        :icon="Heroicon::Minus"
                                        color="gray"
                                        label="One fewer"
                                        wire:click="step({{ $item->id }}, -1)"
                                    />
                                @endif
                            </span>

                            <x-filament::input.wrapper :valid="$problem === ''">
                                <x-filament::input
                                    type="text"
                                    wire:model.live.change="counts.{{ $item->id }}"
                                    placeholder="On hand"
                                    autocomplete="off"
                                    autocapitalize="none"
                                    enterkeyhint="done"
                                    aria-label="How much {{ $item->ingredient->name }}"
                                />
                            </x-filament::input.wrapper>

                            <span>
                                @if ($isCount)
                                    <x-filament::icon-button
                                        :icon="Heroicon::Plus"
                                        color="gray"
                                        label="One more"
                                        wire:click="step({{ $item->id }}, 1)"
                                    />
                                @endif
                            </span>
                        </div>

                        <x-filament::button.group>
                            @foreach (StockLevel::cases() as $level)
                                <x-filament::button
                                    size="sm"
                                    :color="$level->getColor()"
                                    :aria-pressed="$item->stock_level === $level ? 'true' : 'false'"
                                    wire:click="mark({{ $item->id }}, '{{ $level->value }}')"
                                >
                                    {{ $level === StockLevel::Half ? 'Half' : $level->getLabel() }}
                                </x-filament::button>
                            @endforeach
                        </x-filament::button.group>
                    </div>

                    @if ($problem !== '')
                        <div class="mitchen-count-danger mitchen-count-problem">{{ $problem }}</div>
                    @endif
                </div>
            @endforeach
        @endforeach
    </x-filament::section>
</x-filament-panels::page>
