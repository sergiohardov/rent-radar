<?php

namespace App\Services\Matching;

use App\Enums\Answer;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\Search;
use App\Models\SearchCriterion;

/**
 * Checks the saved answers about a listing against the required wishes of a search.
 * The model only says what is written, it is the code that rejects.
 */
final class WishFilter
{
    /**
     * Why the listing does not suit: "Можна з котом: «без тварин»" for every broken wish.
     *
     * @return list<string> empty when it suits
     */
    public function reasons(Search $search, Listing $listing): array
    {
        $answers = $listing->answers->keyBy('criterion_id');
        $reasons = [];

        foreach ($search->wishes->where('required', true) as $wish) {
            $found = $answers->get($wish->criterion_id);

            if ($found !== null && $this->breaks($found, $wish)) {
                $reasons[] = "{$wish->wish}: «{$found->quote}»";
            }
        }

        return $reasons;
    }

    /**
     * Only a clear opposite does. "On conditions" and "not said" are for the person to find out.
     */
    private function breaks(ListingAnswer $found, SearchCriterion $wish): bool
    {
        return $found->answer === match ($wish->expected) {
            Answer::Yes => Answer::No,
            Answer::No => Answer::Yes,
            default => null,
        };
    }
}
