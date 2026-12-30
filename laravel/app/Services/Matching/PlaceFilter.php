<?php

namespace App\Services\Matching;

use App\Enums\DistrictDoubt;
use App\Enums\NeighbourTrust;
use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Listing;
use App\Models\Place;
use App\Models\PlaceAlias;
use App\Models\Search;
use App\Models\SearchPlace;
use App\Services\Places\DistrictInText;
use App\Services\Places\DistrictParts;
use App\Services\Places\FindPlaces;
use App\Services\Places\FoundPlaces;
use App\Services\Places\PlaceName;
use App\Services\Places\Shape;
use App\Services\Places\Whereabouts;
use Illuminate\Support\Collection;

/**
 * Checks whether a listing is in or near one of the places of a search and in none of those the person does
 * not want. Whether it is on the street, in the district or in the complex, the words of the site tell. When it
 * does not name the district, the houses around do. How far it is from a place, its point on the map does, unless
 * that is far from the street the site names.
 */
final class PlaceFilter
{
    /** From the street in the listing to its point, in metres. When it is further, one of them is wrong */
    private const MAX_FROM_STREET = 1000;

    /** With fewer of them around nobody can say that the flat is in another district */
    private const ENOUGH_HOUSES = 3;

    /** @var array<string, FoundPlaces> one listing is compared with many searches, its place is looked for once */
    private array $found = [];

    /** @var array<int, Shape|null> the same place can be a reference point for many searches */
    private array $geometries = [];

    public function __construct(
        private readonly FindPlaces $directory,
        private readonly Whereabouts $whereabouts,
        private readonly DistrictParts $parts,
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
     * Why it is not known whether the flat is in one of the wanted districts.
     *
     * @return array{DistrictDoubt, string}|null the surest reason and the name of the district. null when the
     *                                           doubt is not about a district
     */
    public function doubt(Search $search, Listing $listing): ?array
    {
        $wanted = $search->places->filter(fn (SearchPlace $place) => $place->wanted && $place->isFound());
        $districts = $wanted->map(fn (SearchPlace $place) => $place->place)->filter(fn (?Place $place) => $place?->kind === PlaceKind::District);
        if ($districts->isEmpty() || $this->isInOneOf($wanted, $listing) !== null) {
            return null;
        }

        $named = $districts->first(fn (Place $district) => $this->isInText($district, $listing));
        $nearby = $named ?? $districts->first(fn (Place $district) => $this->isAround($district, $this->housesAround($district, $listing) ?? []));

        return match (true) {
            $named !== null => [DistrictDoubt::InText, $named->name],
            $nearby !== null => [DistrictDoubt::Nearby, $nearby->name],
            $districts->count() === $wanted->count() => [DistrictDoubt::Unconfirmed, $districts->firstOrFail()->name],
            default => null,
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
     * @return non-empty-list<bool|null> an answer for every street the flat may be on: two of them may
     *                                   have one name. null when the bot cannot tell
     */
    private function isThere(SearchPlace $searched, Listing $listing): array
    {
        $place = $searched->place;
        $reach = $searched->reach();
        $shape = $searched->shape ?? ($place === null || $reach === null ? null : $this->geometryOf($place));

        if ($shape === null || $reach === null) {
            return [$place === null ? null : $this->isIn($place, $listing, $searched->wanted)];
        }

        $answers = array_map(fn (Shape $street) => $street->isWithin($reach, $shape), $this->shapesOf($listing));
        // The street may be unknown, but the place itself is named: "ЖК Акрополь"
        $isIn = $place !== null && $this->isIn($place, $listing, $searched->wanted) === true;

        return $isIn ? [true] : ($answers ?: [null]);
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
     * Where the flat is: the house, or all of its street when the site gives no point. The words are more
     * important, so a point far from them is a mistake.
     *
     * @return list<Shape>
     */
    private function shapesOf(Listing $listing): array
    {
        $named = $this->streetsOf($listing) ?: $this->complexesOf($listing);
        $house = $listing->point();

        $isBelieved = $house !== null
            && ($named === [] || array_any($named, fn (Shape $street) => $street->distanceTo($house) <= self::MAX_FROM_STREET));

        return $isBelieved ? [$house] : $named;
    }

    /**
     * @return list<Shape>
     */
    private function streetsOf(Listing $listing): array
    {
        $shapes = [];
        foreach ($this->find($listing->city, PlaceKind::Street, $listing->street)->places ?? [] as $street) {
            $shapes[] = $street->shape;
        }

        return array_values(array_filter($shapes));
    }

    /**
     * @return list<Shape>
     */
    private function complexesOf(Listing $listing): array
    {
        $found = $this->find($listing->city, PlaceKind::Complex, $listing->complex)?->places;
        // "Жемчужина" is forty complexes all over the city
        $shape = $found?->count() === 1 ? $this->whereabouts->of($found[0]) : null;

        return $shape === null ? [] : [$shape];
    }

    /**
     * Not by the kind the person has named: for "район Сахарова" they may have chosen the street.
     */
    private function isIn(Place $place, Listing $listing, bool $wanted): ?bool
    {
        return match ($place->kind) {
            PlaceKind::Street => $this->is($place, $listing->street),
            PlaceKind::Complex => $this->isInComplex($place, $listing),
            PlaceKind::Landmark => null,
            default => $this->isInDistrict($place, $listing, $wanted),
        };
    }

    /**
     * For almost every second flat the site names only the borough. Then the houses around and the owner tell
     * whether it may be in the district. They are no proof, so they never say "yes".
     */
    private function isInDistrict(Place $district, Listing $listing, bool $wanted): ?bool
    {
        $named = $this->is($district, $listing->district);
        $houses = $this->housesAround($district, $listing);
        // An unwanted district next door is no reason to doubt the word of the site
        if ($named === true || $houses === null || (! $wanted && $named === false)) {
            return $named;
        }

        return match (true) {
            $this->isAround($district, $houses), $this->isInText($district, $listing) => null,
            count($houses) >= self::ENOUGH_HOUSES && $this->areNeighboursTrusted($district, $listing) => false,
            default => $named,
        };
    }

    private function areNeighboursTrusted(Place $district, Listing $listing): bool
    {
        return match ($district->neighbour_trust) {
            NeighbourTrust::Full => true,
            NeighbourTrust::WithHouse => $listing->hasHouse(),
            NeighbourTrust::None => false,
        };
    }

    /**
     * The district the site names, when it is the only one with this name.
     */
    public function districtOf(Listing $listing): ?Place
    {
        $found = $this->find($listing->city, PlaceKind::District, $listing->district)?->places;

        return $found?->count() === 1 ? $found[0] : null;
    }

    /**
     * Whether a flat of this district would be rejected, had the site not named it.
     */
    public function isLostByNeighbours(Place $district, Listing $listing): bool
    {
        $houses = $this->housesAround($district, $listing) ?? [];

        return count($houses) >= self::ENOUGH_HOUSES && ! $this->isAround($district, $houses) && ! $this->isInText($district, $listing);
    }

    /**
     * @return list<list<string>>|null what the site calls the districts of the houses around, null without a point
     */
    private function housesAround(Place $district, Listing $listing): ?array
    {
        return $listing->nearby_districts[$district->is_borough ? 'boroughs' : 'districts'] ?? null;
    }

    /**
     * @param  list<list<string>>  $houses
     */
    private function isAround(Place $district, array $houses): bool
    {
        return array_any($houses, fn (array $names) => array_any($names, fn (string $name) => $this->is($district, $name) === true));
    }

    /**
     * Whether the owner says that the flat is there. About every sixth calls the next district his own.
     */
    private function isInText(Place $district, Listing $listing): bool
    {
        $text = PlaceName::latin("{$listing->title}\n{$listing->description}");

        return $this->parts->of($district)->prepend($district)->contains(
            fn (Place $one) => $one->names->contains(fn (PlaceAlias $alias) => DistrictInText::isThere($alias->name, $text)),
        );
    }

    /**
     * Almost half of the listings do not name the complex. Then the text may, and after it the
     * street tells whether the flat may be there.
     */
    private function isInComplex(Place $complex, Listing $listing): ?bool
    {
        if ($listing->complex !== null) {
            return $this->is($complex, $listing->complex);
        }

        $text = "{$listing->title}\n{$listing->description}";
        if ($complex->names->contains(fn (PlaceAlias $alias) => PlaceName::isInText($alias->name, $text))) {
            return true;
        }
        if ($complex->names->contains(fn (PlaceAlias $alias) => PlaceName::isInText($alias->name, $text, includeNearby: true))) {
            return null;
        }

        $streets = $this->find($complex->city, PlaceKind::Street, $complex->street);
        // On the same street there are other houses too, so it is never sure
        $isElsewhere = $streets !== null && $streets->places->every(fn (Place $street) => $this->is($street, $listing->street) === false);

        return $isElsewhere ? false : null;
    }

    /**
     * @param  string|null  $name  what the site calls a place of this kind
     * @return bool|null null when there is no name or it does not tell for sure
     */
    private function is(Place $place, ?string $name): ?bool
    {
        $found = $this->find($place->city, $place->kind, $name)?->places;

        return match (true) {
            $found === null => null,
            $found->contains('id', $place->id) => $this->areNamesakes($found) ? true : null,
            // "Чорна Гора" is in "Печерськ"
            $this->parts->of($place)->contains(fn (Place $part) => $found->contains('id', $part->id)) => true,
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
