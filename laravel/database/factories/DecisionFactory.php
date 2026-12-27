<?php

namespace Database\Factories;

use App\Models\Decision;
use App\Models\Listing;
use App\Models\Search;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A listing suits a search, nothing is unknown.
 *
 * @extends Factory<Decision>
 */
class DecisionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'search_id' => Search::factory(),
            'listing_id' => Listing::factory(),
            'unknown' => [],
            'euro_two_room' => false,
        ];
    }
}
