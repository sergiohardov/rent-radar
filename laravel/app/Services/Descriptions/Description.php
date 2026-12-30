<?php

namespace App\Services\Descriptions;

use App\Ai\ModelUsage;
use App\Enums\Currency;
use App\Enums\EuroTwoRoomChoice;
use App\Enums\Housing;
use App\Models\City;
use App\Models\Criterion;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Models\SearchPlace;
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
     * @param  ModelUsage|null  $usage  null: made from a search, no model was asked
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
        public ?ModelUsage $usage,
        public bool $lastLineCounts = true,
    ) {}

    /**
     * The other way round: a search the person has, to be changed without the model.
     */
    public static function of(Search $search): self
    {
        return new self(
            isSearch: true,
            housing: Housing::Flat,
            cities: [$search->city->name],
            priceMax: $search->price_max,
            currency: $search->price_currency,
            roomsMin: $search->rooms_min,
            roomsMax: $search->rooms_max,
            euroTwoRoom: $search->euro_two_room,
            floorMin: $search->floor_min,
            floorMax: $search->floor_max,
            notLastFloor: $search->not_last_floor,
            areaMin: $search->area_min,
            areaMax: $search->area_max,
            places: array_values($search->places->map(fn (SearchPlace $place) => new MentionedPlace(
                // It was settled before the search was saved
                $place->mention, $place->within, $place->wanted, $place->kind, $place->place_id, isSettled: true,
                radius: $place->radius, shape: $place->shape,
            ))->all()),
            wishes: array_values($search->wishes->map(fn (SearchCriterion $wish) => new DescribedWish(
                $wish->wish, $wish->criterion_id, $wish->criterion->question, $wish->expected, $wish->required,
            ))->all()),
            unclear: [],
            usage: null,
        );
    }

    /**
     * The places stay in the city they are in.
     */
    public function inCity(City $city): self
    {
        return new self(...[...get_object_vars($this), 'cities' => [$city->name], 'places' => []]);
    }

    public function withRooms(?int $min, ?int $max): self
    {
        return new self(...[...get_object_vars($this), 'roomsMin' => $min, 'roomsMax' => $max]);
    }

    public function withPrice(?int $max): self
    {
        return new self(...[...get_object_vars($this), 'priceMax' => $max]);
    }

    public function withFloor(?int $min, ?int $max, bool $notLast): self
    {
        return new self(...[...get_object_vars($this), 'floorMin' => $min, 'floorMax' => $max, 'notLastFloor' => $notLast]);
    }

    public function withArea(?int $min, ?int $max): self
    {
        return new self(...[...get_object_vars($this), 'areaMin' => $min, 'areaMax' => $max]);
    }

    /**
     * @param  list<MentionedPlace>  $places
     */
    public function withPlaces(array $places): self
    {
        return new self(...[...get_object_vars($this), 'places' => $places]);
    }

    /**
     * @param  list<DescribedWish>  $wishes
     */
    public function withWishes(array $wishes): self
    {
        return new self(...[...get_object_vars($this), 'wishes' => $wishes]);
    }

    /**
     * The search as it would be. It is not saved: the person has not confirmed it.
     */
    public function search(City $city): Search
    {
        return (new Search($this->conditions()))
            ->setRelation('city', $city)
            ->setRelation('wishes', new Collection(array_map(fn (DescribedWish $wish) => (new SearchCriterion([
                'criterion_id' => $wish->criterionId,
                'wish' => $wish->wish,
                'expected' => $wish->expected,
                'required' => $wish->required,
            ]))->setRelation('criterion', new Criterion(['question' => $wish->question])), $this->wishes)))
            ->setRelation('places', $this->searchPlaces());
    }

    /**
     * One place under two names, "Сахарова" and "Горького", is there once. The draft keeps both, not
     * to ask about them again.
     *
     * @return Collection<int, SearchPlace>
     */
    private function searchPlaces(): Collection
    {
        $places = [];
        foreach ($this->places as $i => $place) {
            $places[$this->placeKey($i)] ??= new SearchPlace([
                'place_id' => $place->placeId,
                'kind' => $place->kind,
                'mention' => $place->mention,
                'within' => $place->within,
                'wanted' => $place->wanted,
                'radius' => $place->radius,
                'shape' => $place->shape,
            ]);
        }

        return new Collection(array_values($places));
    }

    /**
     * Without one of the places of the search, under whatever names the person has said it.
     *
     * @param  int  $number  in the list of the search, from 0
     */
    public function withoutPlace(int $number): self
    {
        $keys = array_map($this->placeKey(...), array_keys($this->places));
        $removed = array_values(array_unique($keys))[$number] ?? null;

        return $this->withPlaces(array_values(array_filter(
            $this->places,
            fn (int $i) => $keys[$i] !== $removed,
            ARRAY_FILTER_USE_KEY,
        )));
    }

    /**
     * The same for two names of one place.
     */
    private function placeKey(int $i): string
    {
        $place = $this->places[$i];

        // Those that are not in the directory cannot be told to be the same
        return $place->placeId === null ? "unknown {$i}" : "{$place->placeId} {$place->radius} ".($place->wanted ? 'in' : 'not in');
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
