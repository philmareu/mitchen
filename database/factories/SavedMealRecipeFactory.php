<?php

namespace Database\Factories;

use App\Models\Recipe;
use App\Models\SavedMeal;
use App\Models\SavedMealRecipe;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavedMealRecipe>
 */
class SavedMealRecipeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'saved_meal_id' => SavedMeal::factory(),
            'recipe_id' => Recipe::factory(),
        ];
    }

    public function optional(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_optional' => true,
        ]);
    }
}
