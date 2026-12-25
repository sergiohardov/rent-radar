<?php

namespace App\Places;

/**
 * What a person names as a place. For now the bot knows only streets.
 */
enum PlaceKind: string
{
    case Street = 'street';
    case District = 'district';
    /** A residential complex: "59 Жемчужина" */
    case Complex = 'complex';
    /** A park, a station, the sea */
    case Landmark = 'landmark';
}
