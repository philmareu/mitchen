@php
    use App\Enums\Meal;
    use App\Enums\PrepKind;
    use App\Filament\Pages\MealPlan;
    use App\Filament\Resources\Recipes\RecipeResource;
    use Filament\Support\Icons\Heroicon;
@endphp

<x-filament-panels::page>
    {{-- Plain CSS with Filament's color variables: there's no custom theme, so Tailwind classes here wouldn't be compiled. --}}
    <style>
        .mitchen-plan-row {
            display: grid;
            grid-template-columns: 6.5rem repeat(3, minmax(0, 1fr)) minmax(0, 1.3fr);
            gap: 0.75rem 1rem;
            padding: 0.875rem 0;
            border-top: 1px solid var(--gray-200);
        }

        .dark .mitchen-plan-row {
            border-top-color: rgb(255 255 255 / 0.1);
        }

        .mitchen-plan-row:first-child {
            border-top: 0;
            padding-top: 0;
        }

        .mitchen-plan-row:last-child {
            padding-bottom: 0;
        }

        .mitchen-plan-head,
        .mitchen-plan-label {
            font-size: 0.75rem;
            font-weight: 600;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            color: var(--gray-500);
        }

        .dark .mitchen-plan-head,
        .dark .mitchen-plan-label {
            color: var(--gray-400);
        }

        .mitchen-plan-label {
            display: none;
            margin-bottom: 0.375rem;
        }

        .mitchen-plan-date {
            font-weight: 600;
            line-height: 1.25rem;
        }

        .mitchen-plan-date small,
        .mitchen-plan-muted {
            display: block;
            font-size: 0.8125rem;
            font-weight: 400;
            line-height: 1.25rem;
            color: var(--gray-500);
        }

        .dark .mitchen-plan-date small,
        .dark .mitchen-plan-muted {
            color: var(--gray-400);
        }

        .mitchen-plan-row.is-today .mitchen-plan-date {
            color: var(--primary-600);
        }

        .dark .mitchen-plan-row.is-today .mitchen-plan-date {
            color: var(--primary-400);
        }

        .mitchen-plan-row.is-past .mitchen-plan-cell {
            opacity: 0.65;
        }

        .mitchen-plan-cell {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
            min-width: 0;
            font-size: 0.875rem;
            line-height: 1.25rem;
        }

        .mitchen-plan-open {
            display: block;
            width: 100%;
            padding: 0.5rem 0.625rem;
            border: 1px dashed var(--gray-300);
            border-radius: 0.5rem;
            color: var(--gray-500);
            text-align: left;
            cursor: pointer;
        }

        .dark .mitchen-plan-open {
            border-color: rgb(255 255 255 / 0.2);
            color: var(--gray-400);
        }

        .mitchen-plan-open:hover {
            border-color: var(--primary-500);
            color: var(--primary-600);
        }

        .dark .mitchen-plan-open:hover {
            color: var(--primary-400);
        }

        .mitchen-plan-entry,
        .mitchen-plan-task {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            gap: 0.25rem;
            padding: 0.5rem 0.625rem;
            border-radius: 0.5rem;
            background: var(--gray-50);
        }

        .dark .mitchen-plan-entry,
        .dark .mitchen-plan-task {
            background: rgb(255 255 255 / 0.05);
        }

        .mitchen-plan-title {
            font-weight: 600;
            text-align: left;
            cursor: pointer;
        }

        .mitchen-plan-title:hover {
            text-decoration: underline;
        }

        .mitchen-plan-task.is-done .mitchen-plan-task-text {
            text-decoration: line-through;
            color: var(--gray-500);
        }

        .mitchen-plan-danger {
            font-size: 0.8125rem;
            color: var(--danger-600);
        }

        .dark .mitchen-plan-danger {
            color: var(--danger-400);
        }

        .mitchen-plan-links {
            display: flex;
            flex-wrap: wrap;
            gap: 0.25rem 0.75rem;
        }

        @media (max-width: 64rem) {
            .mitchen-plan-row {
                grid-template-columns: minmax(0, 1fr);
            }

            .mitchen-plan-head {
                display: none;
            }

            .mitchen-plan-label {
                display: block;
            }
        }
    </style>

    <x-filament::section>
        <div class="mitchen-plan">
            <div class="mitchen-plan-row mitchen-plan-head">
                <div></div>
                @foreach ($meals as $meal)
                    <div>{{ $meal->getLabel() }}</div>
                @endforeach
                <div>To do ahead</div>
            </div>

            @foreach ($days as $day)
                @php
                    $date = $day['date'];
                    $others = $day['entries']->get(Meal::Other->value, collect());
                @endphp

                <div
                    wire:key="day-{{ $date->toDateString() }}"
                    @class(['mitchen-plan-row', 'is-today' => $date->isToday(), 'is-past' => $date->isBefore(today())])
                >
                    <div class="mitchen-plan-date">
                        {{ $date->isToday() ? 'Today' : $date->format('l') }}
                        <small>{{ $date->format('M j') }}</small>
                    </div>

                    @foreach ($meals as $meal)
                        @php
                            $entries = $day['entries']->get($meal->value, collect());
                        @endphp

                        <div class="mitchen-plan-cell">
                            <div class="mitchen-plan-label">{{ $meal->getLabel() }}</div>

                            @foreach ($entries as $entry)
                                @include('filament.pages.meal-plan-entry', ['entry' => $entry])
                            @endforeach

                            @if ($entries->isEmpty())
                                <button
                                    type="button"
                                    class="mitchen-plan-open"
                                    wire:click="mountAction('plan', { date: '{{ $date->toDateString() }}', meal: '{{ $meal->value }}' })"
                                >
                                    + Plan {{ mb_strtolower($meal->getLabel()) }}
                                </button>
                            @else
                                <div>
                                    <x-filament::link
                                        tag="button"
                                        size="sm"
                                        color="gray"
                                        wire:click="mountAction('plan', { date: '{{ $date->toDateString() }}', meal: '{{ $meal->value }}' })"
                                    >
                                        + Add
                                    </x-filament::link>
                                </div>
                            @endif
                        </div>
                    @endforeach

                    <div class="mitchen-plan-cell">
                        <div class="mitchen-plan-label">To do ahead</div>

                        @foreach ($others as $entry)
                            @include('filament.pages.meal-plan-entry', ['entry' => $entry])
                        @endforeach

                        @foreach ($day['tasks'] as $task)
                            <div
                                wire:key="task-{{ $task->key() }}"
                                @class(['mitchen-plan-task', 'is-done' => $task->isDone])
                            >
                                <x-filament::badge
                                    size="sm"
                                    :color="$task->isDone ? 'gray' : ($task->isTooLate() || $task->isOverdue() ? 'danger' : $task->kind->getColor())"
                                    :icon="$task->isDone ? Heroicon::OutlinedCheck : $task->kind->getIcon()"
                                >
                                    {{ $task->isDone ? 'Done' : $task->kind->getLabel() }}
                                </x-filament::badge>

                                <div class="mitchen-plan-task-text">{{ $task->task }}</div>

                                <div class="mitchen-plan-muted">
                                    For {{ $task->for() }}@if (filled($task->detail)) · {{ $task->detail }}@endif
                                </div>

                                @if ($task->problem !== null)
                                    <div class="mitchen-plan-danger">{{ $task->problem }}</div>
                                @elseif ($task->isOverdue())
                                    <div class="mitchen-plan-danger">Was for {{ mb_strtolower(MealPlan::dayLabel($task->due)) }}</div>
                                @endif

                                @if ($task->kind === PrepKind::Make && $task->ingredient?->madeFrom !== null)
                                    <div class="mitchen-plan-links">
                                        <x-filament::link
                                            size="sm"
                                            color="gray"
                                            :href="RecipeResource::getUrl('view', ['record' => $task->ingredient->madeFrom])"
                                        >
                                            Recipe
                                        </x-filament::link>

                                        <x-filament::link
                                            tag="button"
                                            size="sm"
                                            wire:click="mountAction('plan', { date: '{{ $task->on()->toDateString() }}', meal: '{{ Meal::Other->value }}', makes: {{ $task->ingredient->id }} })"
                                        >
                                            Plan a batch
                                        </x-filament::link>
                                    </div>
                                @endif

                                @if ($task->canBeTicked())
                                    <x-filament::link
                                        tag="button"
                                        size="sm"
                                        wire:click="mountAction('{{ $task->isDone ? 'undoTask' : 'finishTask' }}', { task: '{{ $task->key() }}' })"
                                    >
                                        {{ match (true) {
                                            $task->isDone => 'Not done yet',
                                            $task->kind === PrepKind::Thaw => 'It\'s out of the freezer',
                                            $task->kind === PrepKind::Ripen => 'Ready now',
                                            default => 'Done',
                                        } }}
                                    </x-filament::link>
                                @endif
                            </div>
                        @endforeach

                        <div>
                            <x-filament::link
                                tag="button"
                                size="sm"
                                color="gray"
                                wire:click="mountAction('plan', { date: '{{ $date->toDateString() }}', meal: '{{ Meal::Other->value }}' })"
                            >
                                + Something else
                            </x-filament::link>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </x-filament::section>
</x-filament-panels::page>
