<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * How much time there is to cook this week. It changes from week to week, and an assistant
 * weighs what it suggests with it; the app's own lists don't re-sort on it.
 */
enum TimeToCook: string implements HasDescription, HasLabel
{
    case Busy = 'busy';
    case Normal = 'normal';
    case Project = 'project';

    public function getLabel(): string
    {
        return match ($this) {
            self::Busy => 'Keep it quick',
            self::Normal => 'The usual',
            self::Project => 'Time for a project',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Busy => 'Quick, basic meals with little to do ahead.',
            self::Normal => 'Nothing special either way.',
            self::Project => 'Something from scratch or more involved is welcome.',
        };
    }
}
