<?php

namespace App\Jobs;

use App\Ai\ReadPlaces;
use App\Enums\DailyLimit;
use App\Models\Listing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Finds out from the text where the flat is, then checks the listing against the searches again.
 * Only for a listing that suits somebody but does not tell the place: the rest are not paid for.
 */
class ReadListingPlaces implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public ?int $searchId = null;

    public ?int $started = null;

    public int $tries = 3;

    /** Seconds before another try after a failure */
    public int $backoff = 60;

    /**
     * @param  list<int>  $forUsers  ids of those whose searches ask for the place
     */
    public function __construct(
        public readonly Listing $listing,
        public readonly array $forUsers = [],
        ?int $searchId = null,
        ?int $started = null,
    ) {
        $this->searchId = $searchId;
        $this->started = $started;
    }

    public function handle(ReadPlaces $reader): void
    {
        // The job may run twice, and the second reading would be paid again
        if (! $this->listing->shouldReadPlaces()) {
            // Another job has read it, perhaps for one search only: those of this job still wait
            MatchListing::dispatch($this->listing, $this->searchId, $this->started);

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
        $this->listing->saveIfSameText(fn () => $this->listing->update(['text_places' => $places]));
        // With a new text it comes back here and reads that one
        MatchListing::dispatch($this->listing, $this->searchId, $this->started);
    }
}
