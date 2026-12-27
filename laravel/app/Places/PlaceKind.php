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
    /** A park, a station, the sea: nobody lives there, only near */
    case Landmark = 'landmark';
    /** Between streets that close it */
    case Block = 'block';
    /** Sent from the map of Telegram */
    case Point = 'point';

    /**
     * The others are drawn for one search, there is no name to look for.
     */
    public function isInDirectory(): bool
    {
        return $this !== self::Block && $this !== self::Point;
    }
}
