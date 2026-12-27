<?php

namespace App\Ai;

/**
 * What a model has answered about one listing and what it took.
 */
final readonly class Reading
{
    /**
     * @param  list<ModelAnswer>  $answers
     */
    public function __construct(
        public array $answers,
        public ModelUsage $usage,
    ) {}
}
