<?php

namespace App\Enums;

/**
 * Whether the houses around are enough to say that a flat is not in a district. They are mistaken more often
 * where flats of two districts stand among each other, see CheckNeighbours.
 */
enum NeighbourTrust: string
{
    case Full = 'full';
    /** Only for a flat with the number of its house: without it the point is not exact */
    case WithHouse = 'with house';
    case None = 'none';
}
