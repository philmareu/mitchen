<?php

namespace App\Enums;

use BackedEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

/**
 * What kind of work a planned meal needs before the day it's made (PrepTask): something to take
 * out of the freezer, to buy or make early enough, to wait on while it ripens, or a step the
 * recipe says to do ahead (brine, marinate, soak).
 */
enum PrepKind: string implements HasColor, HasIcon, HasLabel
{
    case Thaw = 'thaw';
    case Buy = 'buy';
    case Make = 'make';
    case Ripen = 'ripen';
    case DoAhead = 'do_ahead';

    public function getLabel(): string
    {
        return match ($this) {
            self::Thaw => 'Thaw',
            self::Buy => 'Buy ahead',
            self::Make => 'Make ahead',
            self::Ripen => 'Ripening',
            self::DoAhead => 'Do ahead',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Thaw => 'info',
            self::Buy => 'warning',
            self::Make => 'primary',
            self::Ripen => 'success',
            self::DoAhead => 'gray',
        };
    }

    public function getIcon(): BackedEnum
    {
        return match ($this) {
            self::Thaw => Heroicon::OutlinedSparkles,
            self::Buy => Heroicon::OutlinedShoppingCart,
            self::Make => Heroicon::OutlinedBeaker,
            self::Ripen => Heroicon::OutlinedSun,
            self::DoAhead => Heroicon::OutlinedClock,
        };
    }
}
