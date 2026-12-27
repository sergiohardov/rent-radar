<?php

namespace App\Services\Places;

use App\Enums\PlaceKind;
use App\Models\Place;

/**
 * Where a place of the directory is on the map. A complex has only the name of its street.
 */
final class Whereabouts
{
    public function __construct(
        private readonly FindPlaces $directory,
    ) {}

    /**
     * @return Shape|null null for a district: the map has no boundary for most of them
     */
    public function of(Place $place): ?Shape
    {
        if ($place->shape !== null || $place->street === null) {
            return $place->shape;
        }

        $found = $this->directory->findSure($place->city, $place->street, PlaceKind::Street, withHidden: true);

        return $found->isSure && $found->places->count() === 1 ? $found->places[0]->shape : null;
    }
}
