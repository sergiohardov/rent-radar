<?php

namespace App\Enums;

/**
 * The site does not name the wanted district, but the flat may be there. The surest first.
 */
enum DistrictDoubt: string
{
    /** The owner names it, and about every sixth calls the next district his own */
    case InText = 'in text';
    /** The site names it at one of the houses around */
    case Nearby = 'nearby';
    /** Nothing says that it is there, and nothing that it is not */
    case Unconfirmed = 'unconfirmed';
}
