<?php

namespace App\Matching;

enum SearchStatus: string
{
    /** New listings are checked against it */
    case Active = 'active';
    /** The person has stopped it for a while, the conditions stay */
    case Paused = 'paused';
}
