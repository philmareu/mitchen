<?php

namespace Database\Factories;

use App\Models\Recipe;
use App\Models\SavedMeal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavedMeal>
 */
class SavedMealFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => ucfirst(fake()->unique()->words(2, true)).' night',
        ];
    }

    /**
     * Not one of the regulars.
     */
    public function resting(): static
    {
        return $this->state(fn (array $attributes) => [
            'in_rotation' => false,
        ]);
    }

    /**
     * With these recipes in it, in order.
     */
    public function of(Recipe ...$recipes): static
    {
        return $this->afterCreating(function (SavedMeal $meal) use ($recipes): void {
            foreach (array_values($recipes) as $sort => $recipe) {
                $meal->recipes()->create(['recipe_id' => $recipe->id, 'sort' => $sort]);
            }
        });
    }

    /**
     * With these plain ingredients, as its own lines.
     */
    public function needing(string ...$ingredients): static
    {
        return $this->afterCreating(function (SavedMeal $meal) use ($ingredients): void {
            foreach (array_values($ingredients) as $sort => $name) {
                $meal->ingredients()->create(['name' => $name, 'sort' => $sort]);
            }
        });
    }
}
