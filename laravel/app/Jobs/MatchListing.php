<?php

namespace App\Jobs;

use App\Enums\Condition;
use App\Models\Decision;
use App\Models\Feed;
use App\Models\Listing;
use App\Models\Search;
use App\Services\Matching\FieldFilter;
use App\Services\Matching\FilterResult;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Checks one new listing against every active search of its city and keeps the
 * ones it suits, each with a card to send. A search with wishes asks about them
 * first. Safe to run again: a decision already made is left as it is.
 */
class MatchListing implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public ?int $searchId = null;

    public ?int $started = null;

    public int $tries = 3;

    /** Seconds before another try after a failure */
    public int $backoff = 60;

    public function __construct(
        public readonly Listing $listing,
        ?int $searchId = null,
        ?int $started = null,
    ) {
        $this->searchId = $searchId;
        $this->started = $started;
    }

    /** A general match is only useful for events after the city's baseline. Requested cards
     *  still go through dispatch() with their search id, even if the listing is older.
     */
    public static function dispatchForEvent(Listing $listing, ?CarbonInterface $baseline): void
    {
        if ($baseline === null || self::hasEventAfter($listing, $baseline)) {
            self::dispatch($listing);
        }
    }

    private static function hasEventAfter(Listing $listing, CarbonInterface $since): bool
    {
        return $listing->created_at?->gt($since) || $listing->last_changed_at?->gt($since);
    }

    public function handle(FieldFilter $filter): void
    {
        $baseline = null;
        if ($this->listing->status !== null) {
            $baseline = Feed::where('city_id', $this->listing->city_id)->where('source', $this->listing->source)
                ->where('enabled', true)->first()?->baseline_at;
            if (! $baseline || $this->listing->status !== 'active' || ! $this->listing->last_checked_at?->gte(now()->subHours(Listing::SHOWN_HOURS))) {
                return;
            }
            if ($this->searchId === null && ! self::hasEventAfter($this->listing, $baseline)) {
                return;
            }
        }
        $suits = [];
        $askForPlace = [];

        $filter = $filter->forPass();
        foreach (Search::active()->when($this->searchId, fn ($query) => $query->whereKey($this->searchId))->with('places.place.city', 'places.place.names')->where('city_id', $this->listing->city_id)->lazyById() as $search) {
            $start = $search->started_at ?? $search->created_at ?? now();
            if ($this->searchId !== null && $this->started !== $search->started_at?->getTimestamp()) {
                continue;
            }
            if ($this->searchId === null && $baseline
                && ! self::hasEventAfter($this->listing, max($baseline, $start))) {
                continue;
            }
            $result = $filter->check($search, $this->listing);
            if (! $result->passes() || $this->isKnownFromAnotherSite($search)) {
                continue;
            }

            // It waits for the place, the others do not
            if (in_array(Condition::Place, $result->unknown, true) && $this->listing->shouldReadPlaces()) {
                $askForPlace[] = $search->user_id;

                continue;
            }

            $this->keep($search, $result);
            $suits[] = $search->id;
        }

        if ($askForPlace !== []) {
            ReadListingPlaces::dispatch($this->listing, array_values(array_unique($askForPlace)), $this->searchId, $this->started);
        }

        if ($suits !== []) {
            Log::info("Listing {$this->listing->url} suits searches: ".implode(', ', $suits));
        }
    }

    /**
     * The same listing on another site has been decided on: one card is enough, and the model
     * would read the same text for money.
     */
    private function isKnownFromAnotherSite(Search $search): bool
    {
        return $this->listing->original_key !== null && $search->decisions()
            ->whereRelation('listing', 'original_key', $this->listing->original_key)
            ->where('listing_id', '!=', $this->listing->id)
            ->exists();
    }

    /**
     * The decision and its card are saved together, as the listing and its check are.
     */
    private function keep(Search $search, FilterResult $result): void
    {
        DB::transaction(function () use ($search, $result) {
            // The unique search + listing pair stops a second row
            $decision = Decision::createOrFirst(
                ['search_id' => $search->id, 'listing_id' => $this->listing->id],
                ['unknown' => $result->unknown, 'euro_two_room' => $result->euroTwoRoom],
            );

            if ($decision->wasRecentlyCreated) {
                $search->wishes()->exists() ? AnswerWishes::dispatch($decision) : SendCard::dispatch($decision);
            }
        });
    }
}
