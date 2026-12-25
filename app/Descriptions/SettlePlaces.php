<?php

namespace App\Descriptions;

use App\Models\City;
use App\Models\Place;
use App\Places\FindPlaces;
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
            if ($place->isLookedFor() && $place->isSettled) {
                $answered[Str::lower($place->mention)] = $place->placeId;
            }
        }

        return $description->withPlaces(array_map(function (MentionedPlace $place) use ($city, $answered) {
            $mention = Str::lower($place->mention);

            return match (true) {
                ! $place->isLookedFor() => $place,
                array_key_exists($mention, $answered) => $place->settled($answered[$mention]),
                default => $this->find($place, $city),
            };
        }, $description->places));
    }

    private function find(MentionedPlace $place, City $city): MentionedPlace
    {
        $found = $this->directory->find($city, $place->mention);
        // Two streets with one name are one here: the text of a listing does not tell them apart either
        $different = $found->places->unique(fn (Place $place) => Str::lower($place->name))->values();

        return $found->isSure && $different->count() === 1
            ? $place->settled($different[0]->id)
            : $place->unclear(
                $different->take(FindPlaces::MAX_ALIKE)->mapWithKeys(fn (Place $place) => [
                    $place->id => $place->name.(isset($found->otherNames[$place->id]) ? " ({$found->otherNames[$place->id]})" : ''),
                ])->all(),
                isAlike: ! $found->isSure,
            );
    }
}
