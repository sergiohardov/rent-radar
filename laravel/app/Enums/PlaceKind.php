<?php

namespace App\Enums;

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
    /** Sent from the map of Telegram */
    case Point = 'point';
}
