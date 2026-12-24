<?php

namespace App\Descriptions;

/**
 * What came of reading a draft.
 */
enum DraftOutcome
{
    /** The draft has the conditions, though the city may still be unknown */
    case Understood;
    /** The message is about something else. A new search waits for a description again, a change stays as it was */
    case NotSearch;
    /** A house, a room or a rent by the day, the draft waits for a description again */
    case OtherHousing;
    /** The model has not answered. The text is kept for another try */
    case Failed;
    /** The person has used up the readings of the day. The description is kept */
    case NoTriesLeft;
    /** All people together have reached the limit of the day. The description is kept */
    case ClosedToday;
    /** Several messages in a row were about something else, for a while the model reads none */
    case OffTopic;
    /** The previous message is still being read */
    case Busy;
    /** While the model was reading, the person confirmed or canceled the draft */
    case Gone;
}
