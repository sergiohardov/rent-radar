<?php

namespace App\Questions;

/**
 * What a model has answered about one listing and what it took.
 */
final readonly class Reading
{
    /**
     * @param  list<ListingAnswer>  $answers
     * @param  int  $outputTokens  the thinking before the answer is paid too and is counted here
     */
    public function __construct(
        public array $answers,
        public string $model,
        public int $inputTokens,
        public int $outputTokens,
    ) {}

    /**
     * @param  list<ListingAnswer>  $answers
     */
    public function withAnswers(array $answers): self
    {
        return new self($answers, $this->model, $this->inputTokens, $this->outputTokens);
    }

    public function costUsd(): float
    {
        $prices = config("ai.models.{$this->model}");

        return ($this->inputTokens * $prices['input_usd'] + $this->outputTokens * $prices['output_usd']) / 1_000_000;
    }
}
