<?php

namespace App\Matching;

/**
 * A condition of a search that code checks against the listing's fields.
 */
enum Condition: string
{
    case Price = 'price';
    case Rooms = 'rooms';
    case Floor = 'floor';
    case NotLastFloor = 'not last floor';
    case Area = 'area';
}
