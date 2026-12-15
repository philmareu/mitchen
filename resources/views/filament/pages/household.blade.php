@php
    /** @var \App\Models\Household $household */
    $daysAgo = $household->weekSetDaysAgo();
@endphp

<x-filament-panels::page>
    {{-- Plain CSS with Filament's color variables: there's no custom theme, so Tailwind classes here wouldn't be compiled. --}}
    <style>
        .mitchen-household-week {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 1rem 2rem;
        }

        .mitchen-household-label {
            font-size: 0.75rem;
            font-weight: 600;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            color: var(--gray-500);
        }

        .dark .mitchen-household-label {
            color: var(--gray-400);
        }

        .mitchen-household-value {
            font-weight: 600;
        }

        .mitchen-household-muted {
            font-size: 0.875rem;
            color: var(--gray-500);
        }

        .dark .mitchen-household-muted {
            color: var(--gray-400);
        }

        .mitchen-household-text {
            white-space: pre-line;
            overflow-wrap: anywhere;
        }

        .mitchen-household-wide {
            grid-column: 1 / -1;
        }

        @media (max-width: 40rem) {
            .mitchen-household-week {
                grid-template-columns: minmax(0, 1fr);
            }
        }
    </style>

    <x-filament::section>
        <x-slot name="heading">This week</x-slot>

        <x-slot name="description">
            @if ($daysAgo === null)
                Not set yet: a week like any other.
            @elseif ($household->isWeekStale())
                Set {{ $daysAgo }} days ago, on {{ $household->week_set_on->format('D, M j') }}. Is it still right?
            @else
                Set {{ $daysAgo === 0 ? 'today' : $household->week_set_on->format('D, M j') }}.
            @endif
        </x-slot>

        <div class="mitchen-household-week">
            <div>
                <div class="mitchen-household-label">Money</div>
                <div class="mitchen-household-value">{{ $household->week_budget->getLabel() }}</div>
                <div class="mitchen-household-muted">{{ $household->week_budget->getDescription() }}</div>
            </div>

            <div>
                <div class="mitchen-household-label">Time</div>
                <div class="mitchen-household-value">{{ $household->week_time->getLabel() }}</div>
                <div class="mitchen-household-muted">{{ $household->week_time->getDescription() }}</div>
            </div>

            @if (filled($household->week_note))
                <div class="mitchen-household-wide">
                    <div class="mitchen-household-label">Also</div>
                    <div class="mitchen-household-text">{{ $household->week_note }}</div>
                </div>
            @endif
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Who eats here</x-slot>

        @if (filled($household->notes))
            <div class="mitchen-household-text">{{ $household->notes }}</div>
        @else
            <div class="mitchen-household-muted">
                Nothing yet. Say who you cook for, what they like and what they won't eat, and your assistant keeps it in mind.
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
