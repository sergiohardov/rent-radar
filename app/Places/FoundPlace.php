<?php

namespace App\Places;

/**
 * A place from outside, not saved yet.
 */
final readonly class FoundPlace
{
    public function __construct(
        public string $name,
        public Shape $shape,
    ) {}
}
