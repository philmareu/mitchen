<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where something sits in a day of the meal plan. Breakfast, lunch and dinner are the core
 * meals: the plan shows each one for every day, filled or not. Other is anything else worth
 * planning for (a snack, a dessert, a batch of pickles) and only shows when there is something.
 */
enum Meal: string implements HasLabel
{
    case Breakfast = 'breakfast';
    case Lunch = 'lunch';
    case Dinner = 'dinner';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Breakfast => 'Breakfast',
            self::Lunch => 'Lunch',
            self::Dinner => 'Dinner',
            self::Other => 'Something else',
        };
    }

    public function isCore(): bool
    {
        return $this !== self::Other;
    }

    /**
     * The meals every day has a slot for, in order.
     *
     * @return list<self>
     */
    public static function core(): array
    {
        return [self::Breakfast, self::Lunch, self::Dinner];
    }

    /**
     * The order in a day.
     */
    public function rank(): int
    {
        return (int) array_search($this, self::cases(), true);
    }

    /**
     * The meal a recipe of this course is usually planned for.
     */
    public static function forCourse(?Course $course): self
    {
        return match ($course) {
            Course::Breakfast => self::Breakfast,
            Course::Main, Course::Side, Course::Soup, Course::Salad, null => self::Dinner,
            default => self::Other,
        };
    }
}
