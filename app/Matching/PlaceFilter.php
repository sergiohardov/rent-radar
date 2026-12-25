<?php

namespace App\Matching;

use App\Models\Listing;
use App\Models\Place;
use App\Models\Search;
use App\Models\SearchPlace;
use App\Places\FindPlaces;
use App\Places\FoundPlaces;
use App\Places\PlaceKind;

/**
 * Checks whether a listing is in one of the places of a search: on the street or in the district.
 * Both come from the words of the site, not from its point on the map: some sites give none, some
 * only about where it is.
 */
final class PlaceFilter
{
    /** @var array<string, FoundPlaces> one listing is compared with many searches, its place is looked for once */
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

        // "Сахарова or ЖК Акрополь": the bot does not know where a complex is yet, so any flat may suit
        if ($wanted->contains(fn (SearchPlace $place) => ! $place->kind->isInDirectory())) {
            return true;
        }

        // A place the person goes on without is empty
        $places = $wanted->map(fn (SearchPlace $place) => $place->place)->filter();
        if ($places->isEmpty()) {
            return true;
        }

        // Not by the kind the person has named: for "район Сахарова" they may have chosen the street
        $answers = $places->map(fn (Place $place) => $place->kind === PlaceKind::Street
            ? $this->isOnStreet($place, $listing)
            : $this->isInDistrict($place, $listing));

        return match (true) {
            $answers->contains(true) => true,
            $answers->containsStrict(null) => null,
            default => false,
        };
    }

    private function isOnStreet(Place $street, Listing $listing): ?bool
    {
        $found = $this->find($street, $listing->street);

        return $found?->places->contains('id', $street->id);
    }

    private function isInDistrict(Place $district, Listing $listing): ?bool
    {
        $found = $this->find($district, $listing->district);

        return match (true) {
            $found === null => null,
            $found->places->contains('id', $district->id) => true,
            // "Приморський" is said of a flat in Аркадія too, and the other way round
            $found->places->contains(fn (Place $place) => $place->is_borough !== $district->is_borough) => null,
            default => false,
        };
    }

    /**
     * What the site calls a place of this kind, in the directory.
     *
     * @return FoundPlaces|null null when the site does not say or the name is only alike:
     *                          it may be another place, and that is no reason to reject
     */
    private function find(Place $wanted, ?string $name): ?FoundPlaces
    {
        if ($name === null) {
            return null;
        }

        $found = $this->found["{$wanted->city_id} {$wanted->kind->value} {$name}"] ??= $this->directory->find($wanted->city, $name, $wanted->kind);

        return $found->isSure ? $found : null;
    }
}
