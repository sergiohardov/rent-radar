<?php

namespace App\Descriptions;

/**
 * What the person wants to rent. The bot looks only for flats for a long time, and has to say so.
 */
enum Housing: string
{
    case Flat = 'flat';
    case House = 'house';
    /** A room in a shared flat or a dormitory */
    case Room = 'room';
    /** Anything by the day */
    case Daily = 'daily';
}
