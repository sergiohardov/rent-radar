<?php

namespace App\Services\Matching;

use App\Enums\Condition;

/**
 * How one listing meets the conditions of one search.
 */
final readonly class FilterResult
{
    /**
     * @param  list<Condition>  $failed  every reason to reject, not only the first
     * @param  list<Condition>  $unknown  the search asks, but the listing does not say
     * @param  bool  $euroTwoRoom  two rooms are wanted, and this looks like a euro two-room flat
     */
    public function __construct(
        public array $failed,
        public array $unknown,
        public bool $euroTwoRoom,
    ) {}

    /**
     * What is unknown does not reject: a good flat is not lost because of an empty field.
     */
    public function passes(): bool
    {
        return $this->failed === [];
    }
}
