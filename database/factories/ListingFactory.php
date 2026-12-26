<?php

namespace Database\Factories;

use App\Models\City;
use App\Models\Listing;
use App\Money\Currency;
use App\Sources\SourceName;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A two-room flat for 12 000 hryvnias, everything about it is known.
 *
 * @extends Factory<Listing>
 */
class ListingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $id = fake()->unique()->numerify('########');

        return [
            'source' => SourceName::DimRia,
            'external_id' => $id,
            'original_key' => "dimria:{$id}",
            'city_id' => City::factory(),
            'url' => "https://dom.ria.com/uk/realty-{$id}.html",
            'address' => 'вул. Генуезька, 1 · Аркадія',
            'price' => 12000,
            'currency' => Currency::Uah,
            'rooms' => 2,
            'floor' => 5,
            'floors_total' => 9,
            'area' => 50,
            'photo_urls' => ['https://cdn.riastatic.com/photos/1.jpg', 'https://cdn.riastatic.com/photos/2.jpg'],
            'raw' => [],
        ];
    }
}
