<?php

namespace App\Services\Questions;

use App\Ai\ModelUsage;
use App\Ai\Quote;
use App\Contracts\ListingReader;
use App\Enums\Answer;
use App\Exceptions\ModelFailed;
use App\Models\Listing;
use App\Models\ModelCall;

/**
 * Asks a model about a listing and does not take its word: an answer counts only
 * when its quote is really in the text the model has read. Every call is written
 * down with its cost, the failed ones too.
 */
final class AskListing
{
    public function __construct(
        private readonly ListingReader $reader,
    ) {}

    /**
     * @param  non-empty-array<int, string>  $questions
     * @param  list<int>  $forUsers  ids of those whose questions they are
     *
     * @throws ModelFailed
     */
    public function ask(Listing $listing, array $questions, ?string $model = null, array $forUsers = []): Reading
    {
        $text = $this->text($listing);
        $startedAt = hrtime(true);

        try {
            $reading = $this->reader->ask($text, $questions, $model);
        } catch (ModelFailed $e) {
            ModelCall::record($e->paid ?? new ModelUsage($model ?? config('ai.model'), 0, 0), $startedAt, failed: true, listing: $listing, forUsers: $forUsers);

            throw $e;
        }

        ModelCall::record($reading->usage, $startedAt, failed: false, listing: $listing, forUsers: $forUsers);

        return new Reading(array_map(
            fn (ModelAnswer $answer) => $this->isProven($answer, $text)
                ? $answer
                : new ModelAnswer($answer->question, Answer::Unknown, null),
            $reading->answers,
        ), $reading->usage);
    }

    private function text(Listing $listing): string
    {
        return implode("\n\n", array_filter([
            $listing->title,
            $listing->address,
            $listing->description,
            $listing->details !== [] ? 'Позначки на сайті: '.implode('; ', $listing->details) : null,
        ]));
    }

    private function isProven(ModelAnswer $answer, string $text): bool
    {
        return $answer->answer !== Answer::Unknown && Quote::isIn((string) $answer->quote, $text);
    }
}
