<?php

namespace Database\Factories;

use App\Models\Criterion;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Questions\Answer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ListingAnswer>
 */
class ListingAnswerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'listing_id' => Listing::factory(),
            'criterion_id' => Criterion::factory(),
            'answer' => Answer::Unknown,
            'quote' => null,
        ];
    }
}
