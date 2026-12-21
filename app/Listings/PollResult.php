<?php

namespace App\Listings;

final readonly class PollResult
{
    public function __construct(
        public PollOutcome $outcome,
        public int $read,
        public int $new,
    ) {}
}
