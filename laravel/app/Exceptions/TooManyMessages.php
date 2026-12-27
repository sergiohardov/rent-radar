<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Telegram asks to wait before the next message.
 */
final class TooManyMessages extends RuntimeException
{
    public function __construct(
        public readonly int $retryAfter,
    ) {
        parent::__construct("Telegram asks to wait {$retryAfter} seconds");
    }
}
