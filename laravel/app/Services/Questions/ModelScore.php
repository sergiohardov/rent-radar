<?php

namespace App\Services\Questions;

use App\Enums\Answer;

/**
 * How a model did on the labelled listings. Mistakes are not equal: a wrong "yes"
 * or "no" loses a good flat or brings a bad one, while a needless "unknown" only
 * leaves a note on the card.
 */
final class ModelScore
{
    public int $right = 0;

    /** A sure answer that is not true */
    public int $wrong = 0;

    /** "Unknown" or "conditional" where the listing says more */
    public int $vague = 0;

    /** Listings the model gave no answer about */
    public int $failed = 0;

    public float $costUsd = 0;

    public float $seconds = 0;

    private int $listings = 0;

    /**
     * @param  list<Answer>  $expected  any of them is right: some listings can be read in two ways
     */
    public function add(array $expected, Answer $actual): bool
    {
        if (in_array($actual, $expected, true)) {
            $this->right++;

            return true;
        }

        in_array($actual, [Answer::Yes, Answer::No], true) ? $this->wrong++ : $this->vague++;

        return false;
    }

    public function addReading(Reading $reading, float $seconds): void
    {
        $this->listings++;
        $this->costUsd += $reading->usage->costUsd();
        $this->seconds += $seconds;
    }

    public function costPerListing(): float
    {
        return $this->costUsd / max($this->listings, 1);
    }

    public function secondsPerListing(): float
    {
        return $this->seconds / max($this->listings, 1);
    }
}
