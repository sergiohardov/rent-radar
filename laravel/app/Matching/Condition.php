<?php

namespace App\Matching;

/**
 * A condition of a search that code checks against the listing's fields.
 */
enum Condition: string
{
    case Price = 'price';
    case Rooms = 'rooms';
    /** Only when the person does not want one, see EuroTwoRoomChoice */
    case EuroTwoRoom = 'euro two-room';
    case Floor = 'floor';
    case NotLastFloor = 'not last floor';
    case Area = 'area';
    /** The street, the district or the complex */
    case Place = 'place';
}
