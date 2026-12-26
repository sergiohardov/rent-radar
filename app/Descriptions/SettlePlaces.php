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
                isset($answered[$mention]) => $place->settled($answered[$mention]),
                default => $this->find($place, $city, mayAsk: ! array_key_exists($mention, $answered)),
            };
        }, $description->places));
    }

    /**
     * @param  bool  $mayAsk  false: the person goes on without this place. An admin may have added
     *                        it since then, but if it is still unclear, they are not asked again
     */
    private function find(MentionedPlace $place, City $city, bool $mayAsk): MentionedPlace
    {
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
