<?php

namespace App\Matching;

use App\Models\Listing;
use App\Models\Search;
use App\Money\ExchangeRates;

/**
 * Checks the listing's fields against the conditions of a search. It changes
 * neither: one listing is compared with many searches, and each has its own result.
 */
final class FieldFilter
{
    public function __construct(
        private readonly ExchangeRates $rates,
    ) {}

    public function check(Search $search, Listing $listing): FilterResult
    {
        $failed = $unknown = [];

        foreach (Condition::cases() as $condition) {
            match ($this->meets($condition, $search, $listing)) {
                true => null,
                false => $failed[] = $condition,
                null => $unknown[] = $condition,
            };
        }

        return new FilterResult($failed, $unknown);
    }

    /**
     * @return bool|null null when the search asks, but the listing does not say
     */
    private function meets(Condition $condition, Search $search, Listing $listing): ?bool
    {
        return match ($condition) {
            Condition::Price => $this->isWithinBudget($search, $listing),
            Condition::Rooms => $this->inRange($listing->rooms, $search->rooms_min, $search->rooms_max),
            Condition::Floor => $this->inRange($listing->floor, $search->floor_min, $search->floor_max),
            Condition::NotLastFloor => $search->not_last_floor ? $this->isBelowLastFloor($listing) : true,
            Condition::Area => $this->inRange($listing->area, $search->area_min, $search->area_max),
        };
    }

    /**
     * Different currencies are compared in hryvnias. Without a rate the price is unknown.
     */
    private function isWithinBudget(Search $search, Listing $listing): ?bool
    {
        if ($search->price_max === null) {
            return true;
        }
        if ($listing->price === null || $listing->currency === null) {
            return null;
        }
        if ($listing->currency === $search->price_currency) {
            return $listing->price <= $search->price_max;
        }

        $priceRate = $this->rates->uahPer($listing->currency);
        $budgetRate = $this->rates->uahPer($search->price_currency);
        if ($priceRate === null || $budgetRate === null) {
            return null;
        }

        return $listing->price * $priceRate <= $search->price_max * $budgetRate;
    }

    /**
     * Both limits are inclusive, and an empty one does not limit.
     */
    private function inRange(int|float|null $value, ?int $min, ?int $max): ?bool
    {
        if ($min === null && $max === null) {
            return true;
        }
        if ($value === null) {
            return null;
        }

        return ($min === null || $value >= $min) && ($max === null || $value <= $max);
    }

    private function isBelowLastFloor(Listing $listing): ?bool
    {
        if ($listing->floor === null || $listing->floors_total === null) {
            return null;
        }

        return $listing->floor < $listing->floors_total;
    }
}
