<?php

namespace App\Descriptions;

use App\Ai\ModelUsage;
use App\Matching\EuroTwoRoomChoice;
use App\Money\Currency;

/**
 * How the model has understood the person. An empty condition means that they did not name it.
 */
final readonly class Description
{
    /**
     * @param  bool  $isSearch  false: the message is about something else
     * @param  list<string>  $cities  in Ukrainian, as the person named them: none, one or several
     * @param  list<MentionedPlace>  $places
     * @param  list<DescribedWish>  $wishes
     * @param  list<string>  $unclear  what a listing will not tell, in the words of the person
     */
    public function __construct(
        public bool $isSearch,
        public Housing $housing,
        public array $cities,
        public ?int $priceMax,
        public Currency $currency,
        public ?int $roomsMin,
        public ?int $roomsMax,
        public EuroTwoRoomChoice $euroTwoRoom,
        public ?int $floorMin,
        public ?int $floorMax,
        public bool $notLastFloor,
        public ?int $areaMin,
        public ?int $areaMax,
        public array $places,
        public array $wishes,
        public array $unclear,
        public ModelUsage $usage,
    ) {}
}
