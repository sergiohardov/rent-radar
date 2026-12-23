<?php

namespace App\Questions;

use RuntimeException;
use Throwable;

/**
 * The model has not answered. It is not the same as "the listing does not say".
 */
final class ReadingFailed extends RuntimeException
{
    /**
     * @param  Reading|null  $paid  what the call took, when the model did reply, but the reply is of no use
     */
    public function __construct(string $message, public readonly ?Reading $paid = null, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
