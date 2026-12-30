<?php

namespace App\Console\Commands;

use App\Enums\NeighbourTrust;
use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Listing;
use App\Services\Matching\PlaceFilter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * A district checks itself. The site has named it for some flats, so for them the answer is known: how many
 * would be lost if only the houses around and the owner told it? Where they are many, the houses around are
 * trusted less. The same for every city, nothing is written down by hand.
 */
class CheckNeighbours extends Command
{
    /** So many flats of a district may be lost, in percent */
    private const MAX_LOST = 10;

    /** With fewer flats one house decides for the whole district */
    private const ENOUGH_FLATS = 30;

    protected $signature = 'places:check-neighbours';

    protected $description = 'Find the districts where the houses around are mistaken too often';

    public function handle(PlaceFilter $filter): int
    {
        foreach (City::orderBy('name')->get() as $city) {
            $changed = $this->check($city, $filter);
            if ($changed === []) {
                continue;
            }

            $line = "{$city->name}: houses around are trusted otherwise: ".implode(', ', $changed);
            $this->info($line);
            Log::info($line);
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function check(City $city, PlaceFilter $filter): array
    {
        /** @var array<int, array{flats: int, lost: int, withHouse: int}> $counts by the id of a district */
        $counts = [];
        $listings = Listing::where('city_id', $city->id)->where('status', 'active')->whereNotNull('nearby_districts')->whereNotNull('district')
            ->select('id', 'city_id', 'title', 'description', 'address', 'street', 'district', 'nearby_districts');

        foreach ($listings->lazyById(500) as $listing) {
            $district = $filter->districtOf($listing->setRelation('city', $city));
            if ($district === null) {
                continue;
            }

            $counts[$district->id] ??= ['flats' => 0, 'lost' => 0, 'withHouse' => 0];
            $counts[$district->id]['flats']++;
            if ($filter->isLostByNeighbours($district, $listing)) {
                $counts[$district->id]['lost']++;
                $counts[$district->id]['withHouse'] += (int) $listing->hasHouse();
            }
        }

        $changed = [];
        foreach ($city->places()->where('kind', PlaceKind::District)->orderBy('name')->get() as $district) {
            $trust = $this->trust(...$counts[$district->id] ?? ['flats' => 0, 'lost' => 0, 'withHouse' => 0]);
            if ($trust !== $district->neighbour_trust) {
                $district->forceFill(['neighbour_trust' => $trust])->save();
                $changed[] = "{$district->name} - {$trust->value}";
            }
        }

        return $changed;
    }

    /**
     * @param  int  $withHouse  how many are lost still, if a flat without the number of its house is not rejected
     */
    private function trust(int $flats, int $lost, int $withHouse): NeighbourTrust
    {
        $isFine = fn (int $lost) => $lost * 100 <= $flats * self::MAX_LOST;

        return match (true) {
            $flats < self::ENOUGH_FLATS, $isFine($lost) => NeighbourTrust::Full,
            $isFine($withHouse) => NeighbourTrust::WithHouse,
            default => NeighbourTrust::None,
        };
    }
}
