<?php

namespace Database\Factories;

use App\Enums\Budget;
use App\Enums\TimeToCook;
use App\Models\Household;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Household>
 */
class HouseholdFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'notes' => fake()->sentence(),
        ];
    }

    /**
     * A week with little money and little time, said on a day.
     */
    public function tightAndBusy(string $setOn): static
    {
        return $this->state([
            'week_budget' => Budget::Tight,
            'week_time' => TimeToCook::Busy,
            'week_set_on' => $setOn,
        ]);
    }
}
