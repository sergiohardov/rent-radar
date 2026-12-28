<?php

namespace App\Jobs;

use App\Ai\AskListing;
use App\Enums\DailyLimit;
use App\Enums\DecisionStatus;
use App\Models\Criterion;
use App\Models\Decision;
use App\Models\ListingAnswer;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Services\Matching\WishFilter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;

/**
 * Finds out from the listing what the person wishes to know, then sends the card
 * or rejects the listing if it breaks a required wish.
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

    /** The person has deleted the search: there is nobody to ask for, and that is not a failure */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Decision $decision,
    ) {}

    public function handle(AskListing $ask, WishFilter $filter): void
    {
        // Paused after the matching: the card will not go, so there is nothing to pay for
        if ($this->decision->search->isPaused()) {
            return;
        }

        $listing = $this->decision->listing;

        foreach ($this->questions()->chunk(self::QUESTIONS_AT_ONCE) as $questions) {
            // The card does not wait for tomorrow: a good flat is gone in hours
            if (DailyLimit::Listings->isReached()) {
                DailyLimit::Listings->sendLetter();

                break;
            }

            /** @var non-empty-array<int, string> $asked */
            $asked = $questions->all();

            // Saved after every call: a failure of the next one must not make us pay again
            $answers = $ask->ask($listing, $asked, forUsers: $this->usersOf(array_keys($asked)))->answers;
            $isSaved = $listing->saveIfSameText(function () use ($listing, $answers) {
                foreach ($answers as $answer) {
                    ListingAnswer::createOrFirst(
                        ['listing_id' => $listing->id, 'criterion_id' => $answer->question],
                        ['answer' => $answer->answer, 'quote' => $answer->quote],
                    );
                }
            });
            if (! $isSaved) {
                // The change has dropped this decision too, and the listing is matched anew
                return;
            }
        }

        $this->decide($filter);
    }

    /**
     * A flat is worth more than the answers: the card goes and says what was not checked.
     * The answers of the calls that worked still count.
     */
    public function failed(): void
    {
        $this->decide(app(WishFilter::class));
    }

    private function decide(WishFilter $filter): void
    {
        $reasons = $filter->reasons($this->decision->search, $this->decision->listing);

        if ($reasons === []) {
            SendCard::dispatch($this->decision);

            return;
        }

        $this->decision->update(['status' => DecisionStatus::Rejected, 'reason' => implode("\n", $reasons)]);
    }

    /**
     * Whose questions they are: these people share the cost of the call.
     *
     * @param  list<int>  $criteria
     * @return list<int>
     */
    private function usersOf(array $criteria): array
    {
        return array_values(Search::active()
            ->whereHas('decisions', fn (Builder $decisions) => $decisions->where('listing_id', $this->decision->listing_id))
            ->whereHas('wishes', fn (Builder $wishes) => $wishes->whereIn('criterion_id', $criteria))
            ->distinct()
            ->pluck('user_id')
            ->all());
    }

    /**
     * @return Collection<int, string> by the id of the criterion
     */
    private function questions(): Collection
    {
        $listingId = $this->decision->listing_id;

        return Criterion::query()
            ->whereIn('id', SearchCriterion::select('criterion_id')
                ->whereIn('search_id', Decision::select('search_id')
                    ->where('listing_id', $listingId)
                    ->whereHas('search', fn (Builder $search) => $search->active())))
            ->whereNotIn('id', ListingAnswer::select('criterion_id')->where('listing_id', $listingId))
            ->orderBy('id')
            ->pluck('question', 'id');
    }
}
