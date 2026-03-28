<?php

namespace Database\Factories;

use App\Models\ChildAccountUpgrade;
use App\Models\ChildProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\ChildAccountUpgrade>
 */
class ChildAccountUpgradeFactory extends Factory
{
    protected $model = ChildAccountUpgrade::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'child_profile_id' => ChildProfile::factory(),
            'parent_user_id' => User::factory(),
            'email' => fake()->unique()->safeEmail(),
            'token_hash' => hash('sha256', fake()->sha1()),
            'status' => ChildAccountUpgrade::STATUS_PENDING,
            'expires_at' => now()->addDays(2),
            'completed_at' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (ChildAccountUpgrade $upgrade): void {
            $childProfile = $upgrade->childProfile()->first();

            if ($childProfile && (int) $upgrade->parent_user_id !== (int) $childProfile->parent_user_id) {
                $upgrade->forceFill([
                    'parent_user_id' => $childProfile->parent_user_id,
                ])->save();
            }
        });
    }
}
