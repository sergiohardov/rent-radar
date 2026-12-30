<?php

namespace App\Services\Matching;

use App\Contracts\ExchangeRates;
use App\Enums\Condition;
use App\Enums\EuroTwoRoomChoice;
use App\Enums\EuroTwoRoomSign;
use App\Models\Listing;
use App\Models\Search;

/**
 * Checks the listing's fields against the conditions of a search. It changes
 * neither: one listing is compared with many searches, and each has its own result.
 */
final class FieldFilter
{
    public function __construct(
        private readonly ExchangeRates $rates,
        private readonly EuroTwoRoomDetector $euroTwoRoom,
        private readonly PlaceFilter $place,
    ) {}

    /** One pass compares many listings or searches at the same exchange rates. */
    public function forPass(): self
    {
        return new self($this->rates->snapshot(), $this->euroTwoRoom, $this->place);
    }

    public function check(Search $search, Listing $listing): FilterResult
    {
        $euro = $this->euroTwoRoomSign($search, $listing);
        $failed = $unknown = [];

        foreach (Condition::cases() as $condition) {
            match ($this->meets($condition, $search, $listing, $euro)) {
                true => null,
                false => $failed[] = $condition,
                null => $unknown[] = $condition,
            };
        }

        return new FilterResult(
            $failed,
            $unknown,
            euroTwoRoom: $euro !== null,
            // It takes longer than the fields, so only when the answer matters
            districtDoubt: $failed === [] && in_array(Condition::Place, $unknown, true) ? $this->place->doubt($search, $listing)[0] ?? null : null,
        );
    }

    /**
     * @return bool|null null when the search asks, but the listing does not say
     */
    private function meets(Condition $condition, Search $search, Listing $listing, ?EuroTwoRoomSign $euro): ?bool
    {
        $euroIsFine = $search->euro_two_room === EuroTwoRoomChoice::Flag;

        return match ($condition) {
            Condition::Price => $this->isWithinBudget($search, $listing),
            // One room on the site, two by the text
            Condition::Rooms => $euro !== null && $euroIsFine
                ? true
                : $this->inRange($listing->rooms, $search->rooms_min, $search->rooms_max),
            // The layout alone does not reject: it may be read wrong, and a good flat would be lost
            Condition::EuroTwoRoom => $euroIsFine || $euro !== EuroTwoRoomSign::Named,
            Condition::Floor => $this->inRange($listing->floor, $search->floor_min, $search->floor_max),
            Condition::NotLastFloor => $search->not_last_floor ? $this->isBelowLastFloor($listing) : true,
            Condition::Area => $this->inRange($listing->area, $search->area_min, $search->area_max),
            Condition::Place => $this->place->suits($search, $listing),
        };
    }

    /**
     * Check an explicit exclusion even when no room count was requested. For other searches:
     * three rooms with a kitchen-living room are another flat.
     */
    private function euroTwoRoomSign(Search $search, Listing $listing): ?EuroTwoRoomSign
    {
        $asksForRooms = $search->rooms_min !== null || $search->rooms_max !== null;
        if ($listing->rooms > 2 || ($search->euro_two_room !== EuroTwoRoomChoice::Reject
            && (! $asksForRooms || $this->inRange(2, $search->rooms_min, $search->rooms_max) !== true))) {
            return null;
        }

        return $this->euroTwoRoom->detect($listing->title, $listing->description);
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
