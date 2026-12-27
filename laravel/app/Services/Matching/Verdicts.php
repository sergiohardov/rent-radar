<?php

namespace App\Services\Matching;

use App\Enums\Condition;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\Search;

/**
 * Why a listing has or has not come to each of those who look for a flat in its city. Decisions by
 * the fields are not saved, almost every listing fails them, so they are made anew when asked.
 */
final class Verdicts
{
    public function __construct(
        private readonly FieldFilter $filter,
    ) {}

    /**
     * @return list<array{search: Search, decision: Decision|null, failed: list<Condition>}>
     */
    public function of(Listing $listing): array
    {
        $decisions = $listing->decisions()->get()->keyBy('search_id');
        $searches = Search::with('user', 'places.place.city', 'places.place.names')->where('city_id', $listing->city_id)->get();

        $filter = $this->filter->forPass();

        return array_values($searches
            // A paused search has nothing to say of a listing it has not seen
            ->filter(fn (Search $search) => ! $search->isPaused() || $decisions->has($search->id))
            ->map(fn (Search $search) => [
                'search' => $search,
                'decision' => $decisions->get($search->id),
                'failed' => $decisions->has($search->id) ? [] : $filter->check($search, $listing)->failed,
            ])
            ->all());
    }
}
