<?php

namespace App\Jobs;

use App\Enums\DailyLimit;
use App\Models\Listing;
use App\Services\Places\ReadPlaces;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Finds out from the text where the flat is, then checks the listing against the searches again.
 * Only for a listing that suits somebody but does not tell the place: the rest are not paid for.
 */
class ReadListingPlaces implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Seconds before another try after a failure */
    public int $backoff = 60;

    /**
     * @param  list<int>  $forUsers  ids of those whose searches ask for the place
     */
    public function __construct(
        public readonly Listing $listing,
        public readonly array $forUsers = [],
    ) {}

    public function handle(ReadPlaces $reader): void
    {
        // The job may run twice, and the second reading would be paid again
        if (! $this->listing->shouldReadPlaces()) {
            return;
        }

        if (DailyLimit::Listings->isReached()) {
            DailyLimit::Listings->sendLetter();
            $this->keep([]);

            return;
        }

        $this->keep($reader->read($this->listing, $this->forUsers));
    }

    /**
     * A good flat is not lost: the card says that the place is not known.
     */
    public function failed(): void
    {
        $this->keep([]);
    }

    /**
     * @param  list<array{kind: string, name: string}>  $places
     */
    private function keep(array $places): void
    {
        $this->listing->update(['text_places' => $places]);
        MatchListing::dispatch($this->listing);
    }
}
