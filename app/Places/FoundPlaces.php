<?php

namespace App\Places;

use App\Models\Place;
use Illuminate\Support\Collection;

/**
 * What the directory has for a name. Several places are possible even when it is sure: two
 * streets with one name, or only a part of the name is given.
 */
final readonly class FoundPlaces
{
    /**
     * @param  Collection<int, Place>  $places
     * @param  bool  $isSure  false: the names are only alike, "Львівська" and "Ольвійська" are too. A person
     *                        may be asked "did you mean...", but a flat must not be rejected by this
     */
    public function __construct(
        public Collection $places,
        public bool $isSure,
    ) {}
}
