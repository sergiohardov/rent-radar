<?php

namespace App\Services\Places;

use App\Enums\PlaceKind;
use App\Models\Place;
use Illuminate\Support\Collection;

/**
 * Small districts inside another small one. For the site they are four equal names, but people who say
 * "Печерськ" mean all of it. By hand, and only where it is known for sure: for the rest the houses around
 * tell. https://uk.wikipedia.org/wiki/Печерськ
 */
final class DistrictParts
{
    /** The city => the district => what is inside, by their main names in the directory */
    private const PARTS = [
        'Київ' => ['Печерськ' => ['Звіринець', 'Черепанова гора', 'Чорна Гора']],
    ];

    /** @var array<int, Collection<int, Place>> by the id of a district: it is compared with thousands of flats */
    private array $found = [];

    /**
     * @return Collection<int, Place> those the directory knows
     */
    public function of(Place $district): Collection
    {
        $names = $district->kind === PlaceKind::District ? self::PARTS[$district->city->name][$district->name] ?? [] : [];
        if ($names === []) {
            return collect();
        }

        return $this->found[$district->id] ??= Place::where('city_id', $district->city_id)->where('kind', PlaceKind::District)
            ->whereIn('name', $names)->with('names')->orderBy('name')->get()->toBase();
    }
}
