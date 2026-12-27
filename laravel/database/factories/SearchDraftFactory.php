<?php

namespace Database\Factories;

use App\Models\SearchDraft;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The bot waits for the description.
 *
 * @extends Factory<SearchDraft>
 */
class SearchDraftFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['user_id' => User::factory()];
    }
}
