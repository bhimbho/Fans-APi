<?php

namespace Database\Factories;

use App\Models\Account;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Account> */
class AccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'account-'.fake()->unique()->numberBetween(1, 1_000_000),
            'max_concurrency' => 2,
        ];
    }
}
