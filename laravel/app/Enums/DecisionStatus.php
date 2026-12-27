<?php

namespace App\Enums;

enum DecisionStatus: string
{
    /** Nothing in the listing goes against the search, so far as we know */
    case Approved = 'approved';
    /** The listing breaks a required wish: no card, the reason is kept */
    case Rejected = 'rejected';
}
