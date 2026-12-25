<?php

namespace App\Places;

use App\Models\City;
use App\Models\Place;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fills the directory of streets of a city from OpenStreetMap. Safe to run again: a street
 * keeps its id. Nothing is deleted, the places that are gone from the map are only counted.
 */
final class ImportStreets
{
    /** Pieces with one name further apart are two streets, nearer - one with a gap, say a park */
    private const SAME_STREET_METRES = 2000;

    public function __construct(
        private readonly OpenStreetMap $map,
    ) {}

    /**
     * @throws MapFailed then the directory stays as it was
     */
    public function run(City $city): ImportResult
    {
        // Before the transaction: the answer may take half a minute
        $pieces = $this->map->streetPieces($city);

        return DB::transaction(function () use ($city, $pieces) {
            $saved = $city->places()->get()->groupBy('name');
            $added = $kept = 0;

            foreach (collect($pieces)->groupBy('name') as $name => $sameName) {
                $known = $saved->get($name, new Collection);

                foreach ($this->streets($sameName->pluck('shape')->all()) as $shape) {
                    $place = $known->first(fn (Place $place) => $this->isSameStreet($place->shape, $shape));

                    if ($place === null) {
                        $city->places()->create(['name' => $name, 'shape' => $shape]);
                        $added++;

                        continue;
                    }

                    $place->update(['shape' => $shape]);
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
     * @param  array<Shape>  $pieces  with one name
     * @return list<Shape>
     */
    private function streets(array $pieces): array
    {
        $streets = [];
        foreach ($pieces as $piece) {
            $apart = [];
            foreach ($streets as $street) {
                if ($this->isSameStreet($street, $piece)) {
                    $piece = $street->join($piece);
                } else {
                    $apart[] = $street;
                }
            }
            $streets = [...$apart, $piece];
        }

        return $streets;
    }

    private function isSameStreet(Shape $one, Shape $other): bool
    {
        return $one->distanceTo($other) <= self::SAME_STREET_METRES;
    }
}
