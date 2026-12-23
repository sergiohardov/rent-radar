<?php

namespace App\Questions;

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
     * @throws ReadingFailed
     */
    public function ask(Listing $listing, array $questions, ?string $model = null): Reading
    {
        $text = $this->text($listing);
        $startedAt = hrtime(true);

        try {
            $reading = $this->reader->ask($text, $questions, $model);
        } catch (ReadingFailed $e) {
            $this->writeDown($listing, $e->paid ?? new Reading([], $model ?? config('ai.model'), 0, 0), $startedAt, failed: true);

            throw $e;
        }

        $this->writeDown($listing, $reading, $startedAt, failed: false);

        return $reading->withAnswers(array_map(
            fn (ModelAnswer $answer) => $this->isProven($answer, $text)
                ? $answer
                : new ModelAnswer($answer->question, Answer::Unknown, null),
            $reading->answers,
        ));
    }

    private function writeDown(Listing $listing, Reading $reading, int $startedAt, bool $failed): void
    {
        ModelCall::create([
            // models:compare asks about listings that are not in the database
            'listing_id' => $listing->id,
            'model' => $reading->model,
            'input_tokens' => $reading->inputTokens,
            'output_tokens' => $reading->outputTokens,
            'cost' => (int) ceil(round($reading->costUsd() * 1_000_000, 3)),
            'duration_ms' => intdiv(hrtime(true) - $startedAt, 1_000_000),
            'failed' => $failed,
        ]);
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
