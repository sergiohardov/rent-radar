<?php

namespace App\Services\Places;

use App\Enums\PlaceKind;
use App\Exceptions\MapFailed;
use App\Models\City;
use App\Models\Place;
use App\Models\PlaceAlias;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fills the directory of a city with streets or landmarks from OpenStreetMap. Safe to run again: a place
 * keeps its id. Nothing is deleted, the places that are gone from the map are only counted.
 */
final class ImportFromMap
{
    /** Pieces with one name further apart are two places, nearer - one with a gap, say a park */
    private const SAME_PLACE_METRES = 2000;

    public function __construct(
        private readonly OpenStreetMap $map,
    ) {}

    /**
     * @throws MapFailed then the directory stays as it was
     */
    public function run(City $city, PlaceKind $kind): ImportResult
    {
        // Before the transaction: the answer may take half a minute
        $pieces = $kind === PlaceKind::Street ? $this->map->streetPieces($city) : $this->map->landmarks($city);

        return DB::transaction(function () use ($city, $pieces, $kind) {
            // "Проспект" and "проспект": different people draw the pieces of one street
            $byName = fn (Place|FoundPlace $place) => mb_strtolower($place->name);
            $saved = $city->places()->where('kind', $kind)->get()->groupBy($byName);
            $added = $kept = 0;

            foreach (collect($pieces)->groupBy($byName) as $name => $sameName) {
                $known = $saved->get($name, new Collection);

                foreach ($this->joined($sameName->all()) as $street) {
                    // One an admin has added has no line yet, the map gives it
                    $place = $known->first(fn (Place $place) => $place->shape === null || $this->isSamePlace($place->shape, $street->shape));

                    if ($place === null) {
                        $place = $city->places()->create(['kind' => $kind, 'name' => $street->name, 'shape' => $street->shape]);
                        $this->saveNames($place, $street->names);
                        $added++;

                        continue;
                    }

                    $place->update(['shape' => $street->shape]);
                    $this->saveNames($place, $street->names);
                    // One saved street is for one found: the next one with this name is another
                    $known = $known->reject(fn (Place $other) => $other->is($place));
                    $kept++;
                }
            }

            return new ImportResult($added, $kept, missing: $saved->flatten()->count() - $kept);
        });
    }

    /**
     * Joins the pieces that lie near each other. Each piece is compared with the streets made
     * so far, and may connect two of them.
     *
     * @param  array<FoundPlace>  $pieces  with one name
     * @return list<FoundPlace>
     */
    private function joined(array $pieces): array
    {
        $streets = [];
        foreach ($pieces as $piece) {
            $apart = [];
            foreach ($streets as $street) {
                if ($this->isSamePlace($street->shape, $piece->shape)) {
                    $piece = $street->join($piece);
                } else {
                    $apart[] = $street;
                }
            }
            $streets = [...$apart, $piece];
        }

        return $streets;
    }

    /**
     * Only adds: a name the map has lost is still in old listings.
     *
     * @param  list<string>  $names
     */
    private function saveNames(Place $place, array $names): void
    {
        $rows = [];
        foreach ($names as $name) {
            $normalized = PlaceName::of($name)->normalized();
            // "вулиця Садова" and "ул. Садова" are one name here
            $rows[$normalized] ??= ['place_id' => $place->id, 'name' => $name, 'normalized' => $normalized];
        }
        unset($rows['']);

        PlaceAlias::fillAndInsertOrIgnore(array_values($rows));
    }

    private function isSamePlace(Shape $one, Shape $other): bool
    {
        return $one->distanceTo($other) <= self::SAME_PLACE_METRES;
    }
}
