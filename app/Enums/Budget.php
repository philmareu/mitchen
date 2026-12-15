<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * How much room there is to spend on food this week. It changes from week to week, and an
 * assistant weighs what it suggests with it; the app's own lists don't re-sort on it.
 */
enum Budget: string implements HasDescription, HasLabel
{
    case Tight = 'tight';
    case Normal = 'normal';
    case Splurge = 'splurge';

    public function getLabel(): string
    {
        return match ($this) {
            self::Tight => 'Keep it cheap',
            self::Normal => 'The usual',
            self::Splurge => 'Room to splurge',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Tight => 'Cook from what\'s here and buy as little as possible.',
            self::Normal => 'Nothing special either way.',
            self::Splurge => 'A nicer cut or a special ingredient is fine.',
        };
    }
}
