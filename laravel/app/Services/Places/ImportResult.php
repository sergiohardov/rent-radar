<?php

namespace App\Services\Places;

final readonly class ImportResult
{
    /**
     * @param  int  $missing  saved before, but not on the map any more
     */
    public function __construct(
        public int $added,
        public int $kept,
        public int $missing,
    ) {}
}
