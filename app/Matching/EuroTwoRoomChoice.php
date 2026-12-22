<?php

namespace App\Matching;

/**
 * What a person who wants two rooms thinks of a euro two-room flat.
 */
enum EuroTwoRoomChoice: string
{
    /** Show it with a mark */
    case Flag = 'flag';
    /** "A real two-room flat, not a euro one" */
    case Reject = 'reject';
}
