<?php

namespace App\Telegram;

/**
 * The buttons of all the conditions do not fit on a phone together. The conditions themselves are always shown.
 */
enum EditTab
{
    case RoomsAndPrice;
    case FloorAndArea;
    case City;
}
