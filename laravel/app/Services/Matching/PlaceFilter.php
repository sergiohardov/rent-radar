<?php

namespace App\Services\Matching;

use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Listing;
use App\Models\Place;
use App\Models\PlaceAlias;
use App\Models\Search;
use App\Models\SearchPlace;
use App\Services\Places\FindPlaces;
use App\Services\Places\FoundPlaces;
use App\Services\Places\PlaceName;
use App\Services\Places\Shape;
use App\Services\Places\Whereabouts;
use Illuminate\Support\Collection;

/**
 * Checks whether a listing is in or near one of the places of a search and in none of those the person does
 * not want: on the street, in the district or in the complex. They come from the words of the site, not from its point on the map: some sites give none, some
 * only about where it is.
 */
final class PlaceFilter
{
    /** @var array<string, FoundPlaces> one listing is compared with many searches, its place is looked for once */
    private array $found = [];

    /** @var array<int, Shape|null> the same place can be a reference point for many searches */
    private array $geometries = [];

    public function __construct(
        private readonly FindPlaces $directory,
        private readonly Whereabouts $whereabouts,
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
        $places = $wanted->filter(fn (SearchPlace $place) => $place->isFound());
        if ($places->isEmpty()) {
            return true;
        }

        $answers = $places->flatMap(fn (SearchPlace $place) => $this->isThere($place, $listing));

        return match (true) {
            $answers->contains(true) => true,
            $answers->containsStrict(null) => null,
            default => false,
        };
    }

    private function isOutside(SearchPlace $excluded, Listing $listing): ?bool
    {
        // The bot does not know this place, the person has been told so
        if (! $excluded->isFound()) {
            return true;
        }

        $answers = $this->isThere($excluded, $listing);

        return match (true) {
            $this->areAll(false, $answers) => true,
            // The text may name the complex next door, and a good flat would be lost
            $excluded->place?->kind === PlaceKind::Complex && $listing->complex === null => null,
            $this->areAll(true, $answers) => false,
            // On the unwanted street with one side only, or not known
            default => null,
        };
    }

    /**
     * @return non-empty-list<bool|null> an answer for every name in the listing: a house at a corner
     *                                   is on two streets. null when the bot cannot tell
     */
    private function isThere(SearchPlace $searched, Listing $listing): array
    {
        $place = $searched->place;
        $reach = $searched->reach();
        $shape = $searched->shape ?? ($place === null || $reach === null ? null : $this->geometryOf($place));

        if ($shape === null) {
            return $place === null ? [null] : $this->isIn($place, $listing);
        }

        $answers = array_map(
            fn (Shape $street) => $reach === null ? $street->isInside($shape) : $street->isWithin($reach, $shape),
            $this->shapesOf($listing),
        );
        // The street may be unknown, but the place itself is named: "ЖК Акрополь"
        $isIn = $place === null ? [] : array_filter($this->isIn($place, $listing));

        return $isIn !== [] ? [true] : ($answers ?: [null]);
    }

    /**
     * Only for the lifetime of this filter: an unknown shape is a result worth keeping too.
     */
    private function geometryOf(Place $place): ?Shape
    {
        if (! $place->exists) {
            return $this->whereabouts->of($place);
        }

        if (! array_key_exists($place->id, $this->geometries)) {
            $this->geometries[$place->id] = $this->whereabouts->of($place);
        }

        return $this->geometries[$place->id];
    }

    /**
     * Where the flat is by the names in the listing. The point the site gives is not used: some
     * sites give none, some only about where it is.
     *
     * @return list<Shape>
     */
    private function shapesOf(Listing $listing): array
    {
        return $this->streetsOf($listing) ?: $this->complexesOf($listing);
    }

    /**
     * @return list<Shape>
     */
    private function streetsOf(Listing $listing): array
    {
        $city = $listing->city;
        $shapes = [];
        foreach ($listing->street !== null ? [$listing->street] : $listing->namedInText(PlaceKind::Street) as $name) {
            foreach ($this->find($city, PlaceKind::Street, $name)->places ?? [] as $street) {
                $shapes[] = $street->shape;
            }
        }

        return array_values(array_filter($shapes));
    }

    /**
     * @return list<Shape>
     */
    private function complexesOf(Listing $listing): array
    {
        $city = $listing->city;
        $shapes = [];
        foreach ($listing->complex !== null ? [$listing->complex] : $listing->namedInText(PlaceKind::Complex) as $name) {
            $found = $this->find($city, PlaceKind::Complex, $name)->places ?? null;
            // "Жемчужина" is forty complexes all over the city
            if ($found?->count() === 1) {
                $shapes[] = $this->whereabouts->of($found[0]);
            }
        }

        return array_values(array_filter($shapes));
    }

    /**
     * Not by the kind the person has named: for "район Сахарова" they may have chosen the street.
     *
     * @return non-empty-list<bool|null>
     */
    private function isIn(Place $place, Listing $listing): array
    {
        return match ($place->kind) {
            PlaceKind::Street => $this->isNamed($place, $listing->street, $listing),
            PlaceKind::Complex => $this->isInComplex($place, $listing),
            PlaceKind::Landmark => [null],
            default => $this->isNamed($place, $listing->district, $listing),
        };
    }

    /**
     * Almost half of the listings do not name the complex. Then the text may, and after it the
     * street tells whether the flat may be there.
     *
     * @return non-empty-list<bool|null>
     */
    private function isInComplex(Place $complex, Listing $listing): array
    {
        if ($listing->complex === null) {
            $text = "{$listing->title}\n{$listing->description}";
            if ($complex->names->contains(fn (PlaceAlias $alias) => PlaceName::isInText($alias->name, $text))) {
                return [true];
            }
            if ($complex->names->contains(fn (PlaceAlias $alias) => PlaceName::isInText($alias->name, $text, includeNearby: true))) {
                return [null];
            }
        }

        $answers = $this->isNamed($complex, $listing->complex, $listing);
        if ($listing->complex !== null || $answers !== [null]) {
            return $answers;
        }

        $streets = $this->find($complex->city, PlaceKind::Street, $complex->street);
        // On the same street there are other houses too, so it is never sure
        $isElsewhere = $streets !== null && $streets->places->every(
            fn (Place $street) => $this->areAll(false, $this->isNamed($street, $listing->street, $listing)),
        );

        return [$isElsewhere ? false : null];
    }

    /**
     * The site is asked first. When it does not say, or says only the large district, the words
     * of the owner count.
     *
     * @param  string|null  $name  what the site calls a place of this kind
     * @return non-empty-list<bool|null>
     */
    private function isNamed(Place $place, ?string $name, Listing $listing): array
    {
        $bySite = $this->is($place, $name);
        $byText = array_map(fn (string $name) => $this->is($place, $name), $listing->namedInText($place->kind));

        return $bySite !== null || $byText === [] ? [$bySite] : $byText;
    }

    /**
     * @return bool|null null when there is no name or it does not tell for sure
     */
    private function is(Place $place, ?string $name): ?bool
    {
        $found = $this->find($place->city, $place->kind, $name)?->places;

        return match (true) {
            $found === null => null,
            $found->contains('id', $place->id) => $this->areNamesakes($found) ? true : null,
            // "Приморський" is said of a flat in Аркадія too, and the other way round
            $found->contains(fn (Place $one) => $one->is_borough !== $place->is_borough) => null,
            default => false,
        };
    }

    /**
     * @param  non-empty-list<bool|null>  $answers
     */
    private function areAll(bool $answer, array $answers): bool
    {
        return array_all($answers, fn (?bool $one) => $one === $answer);
    }

    /**
     * Two streets with one name are not told apart. But "Жемчужина" is a part of forty names,
     * and it does not say which of them.
     *
     * @param  Collection<int, Place>  $places
     */
    private function areNamesakes(Collection $places): bool
    {
        return $places->unique(fn (Place $place) => PlaceName::of($place->name)->normalized())->count() === 1;
    }

    /**
     * What this name is in the directory.
     *
     * @return FoundPlaces|null null when there is no name or it is only alike: it may be another
     *                          place, and that is no reason to reject
     */
    private function find(City $city, PlaceKind $kind, ?string $name): ?FoundPlaces
    {
        if ($name === null) {
            return null;
        }

        $found = $this->found["{$city->id} {$kind->value} {$name}"] ??= $this->directory->findSure($city, $name, $kind, withHidden: true);

        return $found->isSure ? $found : null;
    }
}
