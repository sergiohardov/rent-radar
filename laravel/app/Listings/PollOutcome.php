<?php

namespace App\Listings;

/**
 * How a poll of one feed ended.
 */
enum PollOutcome: string
{
    /** Read down to the mark, or to the end of the list: the mark moves to the new top */
    case Complete = 'complete';
    /** No mark yet, read up to the limit: the mark is set */
    case FirstPoll = 'first poll';
    /** The limit came before the mark or among new listings: the mark moves, those below may be missed */
    case PossibleGap = 'possible gap';
    /** The time budget ran out: the mark stays, the next poll reads what was missed */
    case OutOfTime = 'out of time';
    /** The site or the feed failed: the mark stays, the error is kept on the feed */
    case Failed = 'failed';

    /**
     * Whether the list was read far enough to move the mark.
     */
    public function movesMark(): bool
    {
        return in_array($this, [self::Complete, self::FirstPoll, self::PossibleGap], true);
    }
}
