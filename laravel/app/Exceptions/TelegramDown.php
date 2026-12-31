<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Telegram cannot be reached or does not answer as it should. The card can wait until it does.
 */
final class TelegramDown extends RuntimeException
{
    /**
     * @param  int  $unanswered  how many times this card has gone to Telegram without a proper answer, each time it
     *                           may have come. 0 when this time Telegram was not even reached
     */
    public function __construct(string $message = '', public readonly int $unanswered = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
