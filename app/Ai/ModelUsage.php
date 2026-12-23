<?php

namespace App\Ai;

/**
 * What one call to a model took.
 */
final readonly class ModelUsage
{
    /**
     * @param  int  $outputTokens  the thinking before the answer is paid too and is counted here
     */
    public function __construct(
        public string $model,
        public int $inputTokens,
        public int $outputTokens,
    ) {}

    public function costUsd(): float
    {
        $prices = config('ai.models')[$this->model];

        return ($this->inputTokens * $prices['input_usd'] + $this->outputTokens * $prices['output_usd']) / 1_000_000;
    }
}
