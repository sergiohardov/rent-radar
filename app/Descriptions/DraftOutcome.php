<?php

namespace App\Descriptions;

/**
 * What came of reading a draft.
 */
enum DraftOutcome
{
    /** The draft has the conditions, though the city may still be unknown */
    case Understood;
    /** The message is about something else, the draft waits for a description again */
    case NotSearch;
    /** A house, a room or a rent by the day, the draft waits for a description again */
    case OtherHousing;
    /** The model has not answered. The text is kept for another try */
    case Failed;
    /** The previous message is still being read */
    case Busy;
    /** While the model was reading, the person confirmed or canceled the draft */
    case Gone;
}
