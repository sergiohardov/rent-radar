<?php

namespace App\Descriptions;

use App\Ai\ModelUsage;
use App\Matching\EuroTwoRoomChoice;
use App\Models\City;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Money\Currency;
use Illuminate\Database\Eloquent\Collection;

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
     * @param  bool  $lastLineCounts  false: the last correction or answer has nothing about the search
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
        public bool $lastLineCounts = true,
    ) {}

    /**
     * The search as it would be. It is not saved: the person has not confirmed it.
     */
    public function search(City $city): Search
    {
        return (new Search($this->conditions()))
            ->setRelation('city', $city)
            ->setRelation('wishes', new Collection(array_map(fn (DescribedWish $wish) => new SearchCriterion([
                'criterion_id' => $wish->criterionId,
                'wish' => $wish->wish,
                'expected' => $wish->expected,
                'required' => $wish->required,
            ]), $this->wishes)));
    }

    /**
     * @return array<string, mixed> by the columns of a search
     */
    public function conditions(): array
    {
        return [
            'price_max' => $this->priceMax,
            'price_currency' => $this->currency,
            'rooms_min' => $this->roomsMin,
            'rooms_max' => $this->roomsMax,
            'euro_two_room' => $this->euroTwoRoom,
            'floor_min' => $this->floorMin,
            'floor_max' => $this->floorMax,
            'not_last_floor' => $this->notLastFloor,
            'area_min' => $this->areaMin,
            'area_max' => $this->areaMax,
        ];
    }
}
