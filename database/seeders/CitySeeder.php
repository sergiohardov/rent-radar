<?php

namespace Database\Seeders;

use App\Models\City;
use App\Sources\SourceName;
use Illuminate\Database\Seeder;

/**
 * Cities and the sites read in each. Safe to run again: it updates, not duplicates.
 */
class CitySeeder extends Seeder
{
    public function run(): void
    {
        $odesa = City::updateOrCreate(
            ['name' => 'Одеса', 'region' => 'Одеська область'],
            // https://www.openstreetmap.org/relation/1413934
            ['osm_id' => 1413934],
        );

        $this->feed($odesa, SourceName::DimRia, ['state_id' => 12, 'city_id' => 12]);
        $this->feed($odesa, SourceName::Lun, ['geo_id' => 10016589]);
        $this->feed($odesa, SourceName::Olx, ['region_id' => 9, 'city_id' => 62]);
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
        }

        $feed->save();
    }
}
