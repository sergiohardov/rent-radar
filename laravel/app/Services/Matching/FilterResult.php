<?php

namespace App\Services\Matching;

use App\Enums\Condition;
use App\Enums\DistrictDoubt;

/**
 * How one listing meets the conditions of one search.
 */
final readonly class FilterResult
{
    /**
     * @param  list<Condition>  $failed  every reason to reject, not only the first
     * @param  list<Condition>  $unknown  the search asks, but the listing does not say
     * @param  bool  $euroTwoRoom  two rooms are wanted, and this looks like a euro two-room flat
     * @param  DistrictDoubt|null  $districtDoubt  only when the wanted district is unknown
     */
    public function __construct(
        public array $failed,
        public array $unknown,
        public bool $euroTwoRoom,
        public ?DistrictDoubt $districtDoubt = null,
    ) {}

    /**
     * What is unknown does not reject: a good flat is not lost because of an empty field.
     */
    public function passes(): bool
    {
        return $this->failed === [];
    }
}
