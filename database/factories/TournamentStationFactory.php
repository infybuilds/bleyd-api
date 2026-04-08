<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\TournamentStation>
 */
class TournamentStationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->words(2, true) . ' Station',
            'live_stream_url' => fake()->optional()->url(),
            'description' => fake()->optional()->sentence(),
            'is_active' => true,
        ];
    }
}
