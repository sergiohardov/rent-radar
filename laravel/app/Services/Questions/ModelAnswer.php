<?php

namespace App\Services\Questions;

use App\Enums\Answer;

final readonly class ModelAnswer
{
    /**
     * @param  int  $question  the key of the question that was asked
     * @param  string|null  $quote  the words of the listing the answer rests on
     */
    public function __construct(
        public int $question,
        public Answer $answer,
        public ?string $quote,
    ) {}
}
