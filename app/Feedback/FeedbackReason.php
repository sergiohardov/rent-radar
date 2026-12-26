<?php

namespace App\Feedback;

/**
 * What is wrong with a card, in the words of the buttons.
 */
enum FeedbackReason: string
{
    case Place = 'place';
    /** The price, the rooms, the floor or the area */
    case Fields = 'fields';
    case Wish = 'wish';
    /** The flat is already taken */
    case Outdated = 'outdated';
    case NotLiked = 'not_liked';

    /**
     * The last two are not about the bot. Without their own buttons they would be counted as its mistakes.
     */
    public function isAboutBot(): bool
    {
        return in_array($this, [self::Place, self::Fields, self::Wish], true);
    }
}
