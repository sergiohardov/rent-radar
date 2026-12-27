<?php

namespace App\Descriptions;

/**
 * Where the talk about a search has stopped, so what the next message of the person means.
 */
enum DraftStep
{
    /** A new search: the bot waits for the description */
    case Describe;
    /** The model has failed to read the description */
    case Retry;
    /** The person has a search: the bot waits for what to change in it */
    case Change;
    /** The bot has asked which city */
    case City;
    /** The bot does not know which place the person means */
    case Place;
    /** The bot has shown how it understood, and waits for a button or a correction */
    case Confirm;

    /**
     * Whether nothing is understood yet and there is no search behind: a failure loses nothing.
     */
    public function isFirst(): bool
    {
        return $this === self::Describe || $this === self::Retry;
    }
}
