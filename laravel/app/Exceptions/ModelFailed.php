<?php

namespace App\Exceptions;

use App\Ai\ModelUsage;
use RuntimeException;
use Throwable;

/**
 * The model has not answered. It is not the same as "the text does not say".
 */
final class ModelFailed extends RuntimeException
{
    /**
     * @param  ModelUsage|null  $paid  what the call took, when the model did reply, but the reply is of no use
     */
    public function __construct(string $message, public readonly ?ModelUsage $paid = null, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
