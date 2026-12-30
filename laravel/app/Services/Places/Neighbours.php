<?php

namespace App\Services\Places;

use App\Models\City;
use App\Models\Listing;
use App\Models\Place;
use App\Models\PlaceAlias;

/**
 * What districts the site names at the houses around a flat. For almost every second flat it names only
 * the borough, and the houses around tell which small district that may be.
 *
 * @phpstan-type Flat array{point: array{float, float}, district: string, complex: string|null}
 */
final class Neighbours
{
    private const HOUSES = 5;

    /** Further than this it is no neighbour, in metres */
    private const RADIUS = 1000;

    /** Closer than this it is the same house: two owners put the point a little differently */
    private const SAME_HOUSE = 40;

    /** @var array<int, list<string>> the simple names of the boroughs by the id of a city */
    private array $boroughs = [];

    /**
     * @return array{districts: list<list<string>>, boroughs: list<list<string>>}|null houses, the nearest first, and
     *                                                                                 what the site calls the district of each. null when the flat has no point
     */
    public function districtsAround(Listing $flat): ?array
    {
        if ($flat->latitude === null || $flat->longitude === null) {
            return null;
        }

        $inBorough = $inDistrict = [];
        foreach ($this->flatsAround($flat, [$flat->latitude, $flat->longitude]) as $other) {
            $this->isBorough($flat->city, $other['district']) ? $inBorough[] = $other : $inDistrict[] = $other;
        }

        return ['districts' => $this->ofHouses($inDistrict), 'boroughs' => $this->ofHouses($inBorough)];
    }

    /**
     * Only of the same site: another one puts its points in another way, some on the street.
     *
     * @param  array{float, float}  $point
     * @return list<Flat> in other houses, the nearest first
     */
    private function flatsAround(Listing $flat, array $point): array
    {
        [$latitude, $longitude] = $point;
        $latitudes = self::RADIUS / Shape::METRES_IN_DEGREE;
        $longitudes = $latitudes / cos(deg2rad($latitude));

        $rows = Listing::where('city_id', $flat->city_id)->where('source', $flat->source)->whereNotNull('district')
            ->whereBetween('latitude', [$latitude - $latitudes, $latitude + $latitudes])
            ->whereBetween('longitude', [$longitude - $longitudes, $longitude + $longitudes])
            // A large complex has hundreds of flats at one point
            ->distinct()->orderBy('latitude')->orderBy('longitude')
            ->toBase()->get(['latitude', 'longitude', 'district', 'complex']);

        $flats = $metres = [];
        foreach ($rows as $row) {
            $other = ['point' => [(float) $row->latitude, (float) $row->longitude], 'district' => $row->district, 'complex' => $row->complex];
            $away = Shape::metres($point, $other['point']);
            if ($away <= self::RADIUS && ! $this->isSameHouse(['point' => $point, 'complex' => $flat->complex], $other)) {
                $flats[] = $other;
                $metres[] = $away;
            }
        }
        asort($metres);

        return array_map(fn (int $i) => $flats[$i], array_keys($metres));
    }

    /**
     * On the border of two districts the owners in one house name both, so a house has all its names.
     *
     * @param  list<Flat>  $flats  the nearest first
     * @return list<list<string>>
     */
    private function ofHouses(array $flats): array
    {
        $houses = $names = [];
        foreach ($flats as $flat) {
            $house = array_find_key($houses, fn (array $house) => $this->isSameHouse($house, $flat));
            if ($house === null && count($houses) < self::HOUSES) {
                $house = count($houses);
                $houses[] = $flat;
            }
            if ($house !== null) {
                $names[$house][] = $flat['district'];
            }
        }

        return array_map(function (array $ofHouse) {
            sort($ofHouse);

            return array_values(array_unique($ofHouse));
        }, array_values($names));
    }

    /**
     * The houses of one complex too: one owner names its district, the others repeat it.
     *
     * @param  array{point: array{float, float}, complex: string|null}  $one
     * @param  array{point: array{float, float}, complex: string|null}  $other
     */
    private function isSameHouse(array $one, array $other): bool
    {
        return ($one['complex'] !== null && $one['complex'] === $other['complex'])
            || Shape::metres($one['point'], $other['point']) < self::SAME_HOUSE;
    }

    private function isBorough(City $city, string $district): bool
    {
        $this->boroughs[$city->id] ??= array_values($city->places()->where('is_borough', true)->with('names')->get()
            ->flatMap(fn (Place $borough) => $borough->names->map(fn (PlaceAlias $alias) => $alias->normalized))->all());

        return in_array(PlaceName::of($district)->normalized(), $this->boroughs[$city->id], true);
    }
}
