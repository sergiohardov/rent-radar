<?php

namespace Database\Factories;

use App\Models\Criterion;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Questions\Answer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SearchCriterion>
 */
class SearchCriterionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'search_id' => Search::factory(),
            'criterion_id' => Criterion::factory(),
            'wish' => 'Можна з котом',
            'expected' => Answer::Yes,
            'required' => false,
        ];
    }
}
