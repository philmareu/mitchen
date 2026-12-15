<?php

namespace App\Support;

/**
 * How long something takes, said the way a recipe card does: "25 min", "1 hr 10 min", "8 hr".
 */
final class Minutes
{
    /**
     * Null for no time at all.
     */
    public static function format(?int $minutes): ?string
    {
        if ($minutes === null || $minutes <= 0) {
            return null;
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return trim(($hours > 0 ? "{$hours} hr" : '').($rest > 0 ? " {$rest} min" : ''));
    }

    /**
     * Hands-on and total time as a line and what goes under it: "25 min hands-on" over
     * "1 hr 10 min total", just "25 min" when they're the same, and one line when only one is known.
     *
     * @return array{string|null, string|null}
     */
    public static function lines(?int $handsOn, ?int $total): array
    {
        $handsOn = self::format($handsOn);
        $total = self::format($total);

        return match (true) {
            $handsOn === null && $total === null => [null, null],
            $total === null => ["{$handsOn} hands-on", null],
            $handsOn === null => ["{$total} total", null],
            $handsOn === $total => [$total, null],
            default => ["{$handsOn} hands-on", "{$total} total"],
        };
    }

    /**
     * The same in one line: "25 min hands-on · 1 hr 10 min total". Null when neither is known.
     */
    public static function describe(?int $handsOn, ?int $total): ?string
    {
        return implode(' · ', array_filter(self::lines($handsOn, $total))) ?: null;
    }
}
