<?php

namespace App\Jobs;

use App\Enums\Condition;
use App\Enums\DistrictDoubt;
use App\Enums\EuroTwoRoomChoice;
use App\Models\Listing;
use App\Models\Search;
use App\Services\Matching\FieldFilter;
use Generator;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Read from the catalogue in the worker. The webhook only records a page request. */
class ShowResults implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const PAGE = 5;

    private const AT_ONCE = 100;

    /**
     * While the city is being read, the search comes back every minute. It looks at all the listings once
     * in so long, as the exchange rates or the known places may have changed, and in between only at the
     * cards read since then
     */
    private const WHOLE_PASS_HOURS = 1;

    /** What the filter looks at. It takes a column that is not here for empty, and says nothing */
    private const COLUMNS = [
        'id', 'city_id', 'original_key', 'title', 'description', 'address', 'street', 'district', 'complex', 'nearby_districts',
        'price', 'currency', 'rooms', 'area', 'floor', 'floors_total',
        'latitude', 'longitude',
    ];

    public int $uniqueFor = 180;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public readonly int $searchId) {}

    public function uniqueId(): string
    {
        return (string) $this->searchId;
    }

    public function handle(FieldFilter $filter): void
    {
        $search = Search::active()->with('places.place.city', 'places.place.names')->find($this->searchId);
        if (! $search || ! $search->remaining || $search->user->isBusyWithSearch()) {
            return;
        }
        $feeds = $search->city->catalogues();
        $sources = $feeds->whereNotNull('baseline_at')->pluck('source');
        if ($feeds->isNotEmpty() && $sources->isEmpty()) {
            // The list of the city has not been read yet
            return;
        }
        $isCollecting = $search->city->isCollecting();
        // A change of the search moves its start, and then all the listings are new to it
        $wholePass = "whole-pass:{$search->id}:{$search->started_at?->getTimestamp()}";
        // The pass that ends the page is always a whole one
        $since = $isCollecting ? Cache::get($wholePass) : null;
        // A minute earlier: a card may be saved a moment after it was read
        $startedAt = now()->subMinute()->getTimestamp();
        $query = Listing::query()
            ->where('city_id', $search->city_id)->whereIn('source', $sources)
            ->where('status', 'active')
            ->where('last_checked_at', '>=', $since === null ? now()->subHours(Listing::SHOWN_HOURS) : Carbon::createFromTimestamp($since))
            ->whereDoesntHave('decisions', fn (Builder $q) => $q->where('search_id', $search->id))
            ->orderByDesc('published_at')->orderByDesc('id');
        // Only narrow the candidates when SQL cannot discard an unknown field or a different currency.
        if ($search->price_max !== null) {
            $query->where(fn (Builder $q) => $q->whereNull('price')->orWhereNull('currency')
                ->orWhere('currency', '!=', $search->price_currency)->orWhere('price', '<=', $search->price_max));
        }
        if ($search->rooms_min !== null) {
            $min = $search->rooms_min === 2 && $search->euro_two_room === EuroTwoRoomChoice::Flag ? 1 : $search->rooms_min;
            $query->where(fn (Builder $q) => $q->whereNull('rooms')->orWhere('rooms', '>=', $min));
        }
        if ($search->rooms_max !== null) {
            $query->where(fn (Builder $q) => $q->whereNull('rooms')->orWhere('rooms', '<=', $search->rooms_max));
        }
        $query->whereNotExists(fn ($duplicates) => $duplicates->selectRaw('1')->from('decisions')
            ->join('listings as other', 'other.id', '=', 'decisions.listing_id')
            ->where('decisions.search_id', $search->id)->whereColumn('other.original_key', 'listings.original_key'));
        // Not more than a page of each: all that suits a large city would not fit in the memory
        $suitable = ['sure' => [], 'in text' => [], 'nearby' => [], 'unsure' => []];
        $count = 0;
        $seen = [];
        $filter = $filter->forPass();
        foreach ($this->read($query->pluck('id')) as $listing) {
            $listing->setRelation('city', $search->city);
            if ($listing->original_key && isset($seen[$listing->original_key])) {
                continue;
            }
            $result = $filter->check($search, $listing);
            if (! $result->passes()) {
                continue;
            }
            if ($listing->original_key) {
                $seen[$listing->original_key] = true;
            }
            $count++;
            $group = match (true) {
                ! in_array(Condition::Place, $result->unknown, true) => 'sure',
                $result->districtDoubt === DistrictDoubt::InText => 'in text',
                $result->districtDoubt === DistrictDoubt::Nearby => 'nearby',
                default => 'unsure',
            };
            if (count($suitable[$group]) < $search->remaining) {
                $suitable[$group][] = $listing;
            }
        }
        // The site often names only a large part of the city. Such a flat may be far from the place the
        // person has named, so it waits until there are no flats that are surely there or at least may be
        $selected = array_slice(array_merge(...array_values($suitable)), 0, $search->remaining);
        if ($selected === [] && $isCollecting) {
            // The person knows it since they started the search
            Cache::add($wholePass, $startedAt, now()->addHours(self::WHOLE_PASS_HOURS));

            return;
        }

        DB::transaction(function () use ($search, $selected, $count, $isCollecting, $wholePass, $startedAt) {
            $current = Search::active()->lockForUpdate()->find($search->id);
            if (! $current || $current->remaining !== $search->remaining || $current->started_at != $search->started_at) {
                return;
            }
            foreach ($selected as $listing) {
                MatchListing::dispatch($listing->refresh(), $search->id, $search->started_at?->getTimestamp());
            }
            $current->update(['remaining' => $isCollecting ? $current->remaining - count($selected) : 0]);
            // Once for a page, when it is over. In the queue it stands behind the cards
            if ($current->remaining === 0) {
                TellResults::dispatch($current, array_column($selected, 'id'), $count - count($selected), $isCollecting, $search->started_at?->getTimestamp());
            }
            // After a full page some of the listings it has looked at are left for the next one
            if ($current->remaining > 0) {
                Cache::add($wholePass, $startedAt, now()->addHours(self::WHOLE_PASS_HOURS));
            }
        });
    }

    /**
     * In the given order and by parts. The ids are found once: asking for every next part by its offset
     * would walk through all the listings before it again.
     *
     * @param  Collection<int, int>  $ids
     * @return Generator<int, Listing>
     */
    private function read(Collection $ids): Generator
    {
        foreach ($ids->chunk(self::AT_ONCE) as $part) {
            $listings = Listing::select(self::COLUMNS)->findMany($part)->keyBy('id');
            foreach ($part as $id) {
                if ($listing = $listings->get($id)) {
                    yield $listing;
                }
            }
        }
    }
}
