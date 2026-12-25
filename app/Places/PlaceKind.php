<?php

namespace App\Places;

/**
 * What a person names as a place.
 */
enum PlaceKind: string
{
    case Street = 'street';
    case District = 'district';
    /** A residential complex: "59 Жемчужина" */
    case Complex = 'complex';
    /** A park, a station, the sea */
    case Landmark = 'landmark';

    /**
     * The rest is only shown for now.
     */
    public function isInDirectory(): bool
    {
        return $this === self::Street || $this === self::District;
    }
}
