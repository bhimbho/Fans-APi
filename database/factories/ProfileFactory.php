<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Profile> */
class ProfileFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'username' => 'user'.fake()->unique()->numberBetween(1, 1_000_000),
        ];
    }

    /** The brief's last valid state: 120,000 likes at revision 10. */
    public function lastValid(): static
    {
        return $this->state(fn () => [
            'username' => 'madison420ivy',
            'name' => 'Madison Ivy',
            'about' => 'Fixture profile used by the fake upstream.',
            'likes' => 120000,
            'revision' => 10,
            'last_attempt_at' => now()->subDay(),
            'last_success_at' => now()->subDay(),
        ]);
    }
}
