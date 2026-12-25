<?php

namespace App\Matching;

use App\Models\Listing;
use App\Models\Search;
use App\Models\SearchPlace;
use App\Places\FindPlaces;
use App\Places\FoundPlaces;
use App\Places\PlaceKind;

/**
 * Checks whether a listing is on one of the streets of a search. The street comes from the
 * words of the site, not from its point on the map: some sites give none, some only about where it is.
 */
final class StreetFilter
{
    /** @var array<string, FoundPlaces> one listing is compared with many searches, its street is looked for once */
    private array $found = [];

    public function __construct(
        private readonly FindPlaces $directory,
    ) {}

    /**
     * @return bool|null null when the bot cannot tell, then the flat is not lost
     */
    public function suits(Search $search, Listing $listing): ?bool
    {
        $wanted = $search->places->filter(fn (SearchPlace $place) => $place->wanted);

        // "Сахарова or Аркадія": the bot does not know what is in a district yet, so any street may suit
        if ($wanted->contains(fn (SearchPlace $place) => $place->kind !== PlaceKind::Street)) {
            return true;
        }

        // A street the person goes on without has no place
        $streets = $wanted->pluck('place_id')->filter();
        if ($streets->isEmpty()) {
            return true;
        }

        if ($listing->street === null) {
            return null;
        }

        $found = $this->found["{$search->city_id} {$listing->street}"] ??= $this->directory->find($search->city, $listing->street);

        // Only alike names may be another street, that is no reason to reject
        return $found->isSure ? $found->places->pluck('id')->intersect($streets)->isNotEmpty() : null;
    }
}
