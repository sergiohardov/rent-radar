<?php

namespace App\Matching;

use App\Models\City;
use App\Models\Listing;
use App\Models\Place;
use App\Models\PlaceAlias;
use App\Models\Search;
use App\Models\SearchPlace;
use App\Places\FindPlaces;
use App\Places\FoundPlaces;
use App\Places\PlaceKind;
use App\Places\PlaceName;
use Illuminate\Support\Collection;

/**
 * Checks whether a listing is in one of the places of a search and in none of those the person does
 * not want: on the street, in the district or in the complex. They come from the words of the site, not from its point on the map: some sites give none, some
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
        [$wanted, $excluded] = $search->places->partition(fn (SearchPlace $place) => $place->wanted);

        $answers = [
            $this->isInOneOf($wanted, $listing),
            // What is not wanted is stronger: "Аркадія, but not Генуезька"
            ...$excluded->map(fn (SearchPlace $place) => $this->isOutside($place, $listing)),
        ];

        return match (true) {
            in_array(false, $answers, true) => false,
            in_array(null, $answers, true) => null,
            default => true,
        };
    }

    /**
     * @param  Collection<int, SearchPlace>  $wanted
     */
    private function isInOneOf(Collection $wanted, Listing $listing): ?bool
    {
        // "Сахарова or near the station": the bot does not know where a landmark is yet, so any flat may suit
        if ($wanted->contains(fn (SearchPlace $place) => ! $place->kind->isInDirectory())) {
            return true;
        }

        // A place the person goes on without is empty
        $places = $wanted->map(fn (SearchPlace $place) => $place->place)->filter();
        if ($places->isEmpty()) {
            return true;
        }

        $answers = $places->map(fn (Place $place) => $this->isIn($place, $listing));

        return match (true) {
            $answers->contains(true) => true,
            $answers->containsStrict(null) => null,
            default => false,
        };
    }

    private function isOutside(SearchPlace $excluded, Listing $listing): ?bool
    {
        // The bot does not know this place, the person has been told so
        if ($excluded->place === null) {
            return true;
        }

        return match ($this->isIn($excluded->place, $listing)) {
            // The text may name the complex next door, and a good flat would be lost
            true => $excluded->place->kind === PlaceKind::Complex && $listing->complex === null ? null : false,
            false => true,
            null => null,
        };
    }

    /**
     * Not by the kind the person has named: for "район Сахарова" they may have chosen the street.
     */
    private function isIn(Place $place, Listing $listing): ?bool
    {
        return match ($place->kind) {
            PlaceKind::Street => $this->isOnStreet($place, $listing),
            PlaceKind::Complex => $this->isInComplex($place, $listing),
            default => $this->isInDistrict($place, $listing),
        };
    }

    private function isOnStreet(Place $street, Listing $listing): ?bool
    {
        $found = $this->find($street->city, PlaceKind::Street, $listing->street);

        return $found?->places->contains('id', $street->id);
    }

    private function isInDistrict(Place $district, Listing $listing): ?bool
    {
        $found = $this->find($district->city, PlaceKind::District, $listing->district);

        return match (true) {
            $found === null => null,
            $found->places->contains('id', $district->id) => true,
            // "Приморський" is said of a flat in Аркадія too, and the other way round
            $found->places->contains(fn (Place $place) => $place->is_borough !== $district->is_borough) => null,
            default => false,
        };
    }

    /**
     * Almost half of the listings do not name the complex. Then the text may, and after it the
     * street tells whether the flat may be there.
     */
    private function isInComplex(Place $complex, Listing $listing): ?bool
    {
        if ($listing->complex !== null) {
            return $this->find($complex->city, PlaceKind::Complex, $listing->complex)?->places->contains('id', $complex->id);
        }

        $text = "{$listing->title}\n{$listing->description}";
        if ($complex->names->contains(fn (PlaceAlias $alias) => PlaceName::isInText($alias->name, $text))) {
            return true;
        }

        $streets = $this->find($complex->city, PlaceKind::Street, $complex->street)?->places->pluck('id');
        $street = $this->find($complex->city, PlaceKind::Street, $listing->street)?->places->pluck('id');

        // On the same street there are other houses too, so it is never sure
        return $streets === null || $street === null || $streets->intersect($street)->isNotEmpty() ? null : false;
    }

    /**
     * What the site calls a place of this kind, in the directory.
     *
     * @return FoundPlaces|null null when the site does not say or the name is only alike:
     *                          it may be another place, and that is no reason to reject
     */
    private function find(City $city, PlaceKind $kind, ?string $name): ?FoundPlaces
    {
        if ($name === null) {
            return null;
        }

        $found = $this->found["{$city->id} {$kind->value} {$name}"] ??= $this->directory->find($city, $name, $kind, withHidden: true);

        return $found->isSure ? $found : null;
    }
}
