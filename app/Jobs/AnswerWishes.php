<?php

namespace App\Jobs;

use App\Models\Criterion;
use App\Models\Decision;
use App\Models\ListingAnswer;
use App\Models\SearchCriterion;
use App\Questions\AskListing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;

/**
 * Finds out from the listing what the person wishes to know, then sends the card.
 * The questions of all the searches the listing suits go to the model at once, so
 * the next searches find their answers ready.
 */
class AnswerWishes implements ShouldQueue
{
    use Queueable;

    /** The models were compared with this many questions in a call */
    private const QUESTIONS_AT_ONCE = 15;

    public int $tries = 3;

    /** Seconds before another try after a failure */
    public int $backoff = 60;

    public function __construct(
        public readonly Decision $decision,
    ) {}

    public function handle(AskListing $ask): void
    {
        $listing = $this->decision->listing;

        foreach ($this->questions()->chunk(self::QUESTIONS_AT_ONCE) as $questions) {
            /** @var non-empty-array<int, string> $asked */
            $asked = $questions->all();

            // Saved after every call: a failure of the next one must not make us pay again
            foreach ($ask->ask($listing, $asked)->answers as $answer) {
                ListingAnswer::createOrFirst(
                    ['listing_id' => $listing->id, 'criterion_id' => $answer->question],
                    ['answer' => $answer->answer, 'quote' => $answer->quote],
                );
            }
        }

        SendCard::dispatch($this->decision);
    }

    /**
     * A flat is worth more than the answers: the card goes and says what was not checked.
     */
    public function failed(): void
    {
        SendCard::dispatch($this->decision);
    }

    /**
     * @return Collection<int, string> by the id of the criterion
     */
    private function questions(): Collection
    {
        $listingId = $this->decision->listing_id;

        return Criterion::query()
            ->whereIn('id', SearchCriterion::select('criterion_id')
                ->whereIn('search_id', Decision::select('search_id')->where('listing_id', $listingId)))
            ->whereNotIn('id', ListingAnswer::select('criterion_id')->where('listing_id', $listingId))
            ->orderBy('id')
            ->pluck('question', 'id');
    }
}
