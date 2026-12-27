<?php

namespace Database\Factories;

use App\Models\City;
use App\Models\Place;
use App\Services\Places\Shape;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Place>
 */
class PlaceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'city_id' => City::factory(),
            'name' => fake()->unique()->streetName(),
            'shape' => new Shape([[[46.48, 30.72], [46.481, 30.721]]]),
        ];
    }
}
