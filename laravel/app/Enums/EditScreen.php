<?php

namespace App\Enums;

/**
 * What the message where a person changes a search shows: all the conditions, or the values of one of
 * them. The values are what a button sends.
 */
enum EditScreen: string
{
    case Conditions = 'conditions';
    case Rooms = 'rooms';
    case Price = 'price';
    case Floor = 'floor';
    case Area = 'area';
    case City = 'city';
    case Places = 'places';
    case Wishes = 'wishes';
}
