<?php

namespace App\Questions;

use App\Ai\ModelFailed;
use App\Ai\ModelUsage;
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
     *
     * @throws ModelFailed
     */
    public function ask(Listing $listing, array $questions, ?string $model = null): Reading
    {
        $text = $this->text($listing);
        $startedAt = hrtime(true);

        try {
            $reading = $this->reader->ask($text, $questions, $model);
        } catch (ModelFailed $e) {
            ModelCall::record($e->paid ?? new ModelUsage($model ?? config('ai.model'), 0, 0), $startedAt, failed: true, listing: $listing);

            throw $e;
        }

        ModelCall::record($reading->usage, $startedAt, failed: false, listing: $listing);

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
        $quote = $this->words((string) $answer->quote);

        return $answer->answer !== Answer::Unknown
            && $quote !== ''
            && str_contains(" {$this->words($text)} ", " {$quote} ");
    }

    /**
     * Only the words: models change the case, the marks, the spaces and drop emoji.
     */
    private function words(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
    }
}
