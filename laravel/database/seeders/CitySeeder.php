<?php

namespace Database\Seeders;

use App\Enums\SourceName;
use App\Models\City;
use Illuminate\Database\Seeder;

/**
 * Cities and the sites read in each. Safe to run again: it updates, not duplicates.
 */
class CitySeeder extends Seeder
{
    /** The name, the region, the boundary in OpenStreetMap (/relation/<number>) and how each site names the city */
    private const CITIES = [
        ['Одеса', 'Одеська область', 1413934, ['dimria' => ['state_id' => 12, 'city_id' => 12], 'lun' => ['geo_id' => 10016589], 'olx' => ['region_id' => 9, 'city_id' => 62]]],
        ['Київ', 'Київ', 421866, ['dimria' => ['state_id' => 10, 'city_id' => 10], 'lun' => ['geo_id' => 10009580], 'olx' => ['region_id' => 25, 'city_id' => 268]]],
    ];

    public function run(): void
    {
        foreach (self::CITIES as [$name, $region, $osmId, $sites]) {
            $city = City::updateOrCreate(['name' => $name, 'region' => $region], ['osm_id' => $osmId]);

            foreach ($sites as $site => $params) {
                $this->feed($city, SourceName::from($site), $params);
            }
        }
    }

    /**
     * @param  array<string, int>  $params  how the site names the city
     */
    private function feed(City $city, SourceName $source, array $params): void
    {
        $feed = $city->feeds()->firstOrNew(['source' => $source]);
        $feed->fill(['params' => $params]);

        // An admin may have turned it on or off since then
        if (! $feed->exists) {
            // The hosting is abroad: without the relay these sites refuse it every time
            $isReachable = $source === SourceName::DimRia || ! app()->isProduction() || filled(config('sources.relay.url'));
            $feed->enabled = $isReachable;
            if ($source === SourceName::DimRia) {
                $feed->interval_minutes = 10;
            }
        }

        $feed->save();
    }
}
