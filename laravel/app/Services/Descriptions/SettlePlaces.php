<?php

namespace App\Services\Descriptions;

use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Place;
use App\Services\Places\FindPlaces;
use App\Services\Places\PlaceName;
use Illuminate\Support\Str;

/**
 * Looks in the directory for the places a person has named. What is not clear stays open,
 * and the bot asks about it.
 */
final class SettlePlaces
{
    public function __construct(
        private readonly FindPlaces $directory,
    ) {}

    /**
     * @param  Description|null  $before  in the same city: nothing is asked twice
     */
    public function settle(Description $description, City $city, ?Description $before = null): Description
    {
        $answered = [];
        foreach ($before->places ?? [] as $place) {
            if ($place->isSettled) {
                $answered[Str::lower($place->mention)] = $place;
            }
        }

        $places = [];
        foreach ($description->places as $place) {
            $known = $answered[Str::lower($place->mention)] ?? null;

            $places[] = match (true) {
                $known !== null && ($known->placeId !== null || $known->shape !== null) => $place->settled($known->placeId, $known->shape),
                // The model may only keep a point the person has sent, not draw one
                $place->kind === PlaceKind::Point => null,
                default => $this->find($place, $city, mayAsk: $known === null),
            };
        }

        return $description->withPlaces(array_values(array_filter($places)));
    }

    /**
     * @param  bool  $mayAsk  false: the person goes on without this place. An admin may have added
     *                        it since then, but if it is still unclear, they are not asked again
     */
    private function find(MentionedPlace $place, City $city, bool $mayAsk): MentionedPlace
    {
        // "Аркадія" is a beach too, but people mean the district. "Метро Оболонь" is the station
        $district = $place->kind === PlaceKind::Landmark && PlaceName::of($place->mention)->kind === null ? $this->directory->find($city, $place->mention, PlaceKind::District) : null;
        if ($district !== null && $district->isSure && $district->places->count() === 1) {
            return $place->settled($district->places[0]->id)->withoutUsualRadius();
        }

        $found = $this->directory->find($city, $place->mention, $place->kind);
        // "Район Сахарова" is not a district, but there is such a street: the person may choose it
        $isOtherKind = $found->places->isEmpty();
        if ($isOtherKind) {
            $found = $this->directory->find($city, $place->mention);
        }
        $isSure = $found->isSure && ! $isOtherKind;

        // Two streets with one name are one here: the text of a listing does not tell them apart either
        $different = $found->places->unique(fn (Place $place) => Str::lower($place->name))->values();

        if ($isSure && $different->count() === 1) {
            return $place->settled($different[0]->id);
        }

        return $mayAsk
            ? $place->unclear(
                $different->take(FindPlaces::MAX_ALIKE)->mapWithKeys(fn (Place $place) => [
                    $place->id => $place->name.(isset($found->otherNames[$place->id]) ? " ({$found->otherNames[$place->id]})" : ''),
                ])->all(),
                isAlike: ! $isSure,
            )
            : $place->settled(null);
    }
}
