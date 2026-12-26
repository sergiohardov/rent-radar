<?php

namespace App\Feedback;

/**
 * What an admin has decided about a complaint.
 */
enum FeedbackStatus: string
{
    case New = 'new';
    /** The bot was wrong */
    case Confirmed = 'confirmed';
    /** It was not */
    case Rejected = 'rejected';
}
