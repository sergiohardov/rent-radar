<?php

namespace Database\Factories;

use App\Models\ModelCall;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An answered call for a hundredth of a cent.
 *
 * @extends Factory<ModelCall>
 */
class ModelCallFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'listing_id' => null,
            'model' => 'gpt-6-luna',
            'input_tokens' => 600,
            'output_tokens' => 80,
            'cost' => 100,
            'duration_ms' => 1500,
            'failed' => false,
        ];
    }
}
