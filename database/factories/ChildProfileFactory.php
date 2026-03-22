<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\ChildProfile>
 */
class ChildProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $firstName = fake()->firstName();
        $lastName = fake()->lastName();

        return [
            'parent_user_id' => User::factory(),
            'blader_name' => fake()->unique()->userName(),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'gender' => fake()->randomElement(['male', 'female', 'do_not_specify']),
            'birthday' => fake()->dateTimeBetween('-18 years', '-4 years')->format('Y-m-d'),
        ];
    }
}
