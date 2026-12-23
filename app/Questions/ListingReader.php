<?php

namespace App\Questions;

/**
 * A language model that answers questions about the text of a listing.
 */
interface ListingReader
{
    /**
     * @param  non-empty-array<int, string>  $questions
     * @param  string|null  $model  a key of "models" in config/ai.php, null for the default one
     *
     * @throws ReadingFailed
     */
    public function ask(string $text, array $questions, ?string $model = null): Reading;
}
