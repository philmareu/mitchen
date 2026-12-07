<?php

namespace Database\Factories;

use App\Enums\Meal;
use App\Models\MealPlanEntry;
use App\Models\Recipe;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MealPlanEntry>
 */
class MealPlanEntryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'planned_on' => today()->toDateString(),
            'meal' => Meal::Dinner,
            'recipe_id' => Recipe::factory(),
        ];
    }

    public function on(CarbonInterface|string $day, Meal $meal = Meal::Dinner): static
    {
        return $this->state(fn (array $attributes) => [
            'planned_on' => $day instanceof CarbonInterface ? $day->toDateString() : $day,
            'meal' => $meal,
        ]);
    }

    /**
     * Just words instead of a recipe: "Leftovers".
     */
    public function words(string $name = 'Leftovers'): static
    {
        return $this->state(fn (array $attributes) => [
            'recipe_id' => null,
            'name' => $name,
        ]);
    }
}
