<?php

namespace App\Services\Listings;

use App\Enums\PollOutcome;

final readonly class PollResult
{
    public function __construct(
        public PollOutcome $outcome,
        public int $read,
        public int $new,
    ) {}
}
