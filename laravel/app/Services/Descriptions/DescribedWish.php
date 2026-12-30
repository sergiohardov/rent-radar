<?php

namespace App\Services\Descriptions;

use App\Enums\Answer;

/**
 * Something the code cannot compare, so a model will look for it in the text of a listing.
 */
final readonly class DescribedWish
{
    /**
     * @param  string  $wish  what the person wants, in Ukrainian as the whole bot, it is shown on the card
     * @param  int|null  $criterionId  the same question that others have asked, null for a new one
     * @param  Answer  $expected  yes or no
     */
    public function __construct(
        public string $wish,
        public ?int $criterionId,
        public string $question,
        public Answer $expected,
        public bool $required,
    ) {}

    public function withRequired(bool $required): self
    {
        return new self(...[...get_object_vars($this), 'required' => $required]);
    }
}
