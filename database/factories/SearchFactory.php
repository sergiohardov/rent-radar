<?php

namespace Database\Factories;

use App\Models\City;
use App\Models\Search;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An active search without conditions.
 *
 * @extends Factory<Search>
 */
class SearchFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'city_id' => City::factory(),
        ];
    }
}
