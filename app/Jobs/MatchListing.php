<?php

namespace App\Jobs;

use App\Matching\FieldFilter;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\Search;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Checks one new listing against every active search of its city and keeps the
 * ones it suits. Safe to run again: a decision already made is left as it is.
 */
class MatchListing implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Seconds before another try after a failure */
    public int $backoff = 60;

    public function __construct(
        public readonly Listing $listing,
    ) {}

    public function handle(FieldFilter $filter): void
    {
        $suits = [];

        foreach (Search::active()->where('city_id', $this->listing->city_id)->lazyById() as $search) {
            $result = $filter->check($search, $this->listing);
            if (! $result->passes()) {
                continue;
            }

            // The unique search + listing pair stops a second row
            Decision::firstOrCreate(
                ['search_id' => $search->id, 'listing_id' => $this->listing->id],
                ['unknown' => $result->unknown, 'euro_two_room' => $result->euroTwoRoom],
            );
            $suits[] = $search->id;
        }

        if ($suits !== []) {
            Log::info("Listing {$this->listing->url} suits searches: ".implode(', ', $suits));
        }
    }
}
