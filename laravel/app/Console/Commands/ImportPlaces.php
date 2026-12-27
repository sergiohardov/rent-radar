<?php

namespace App\Console\Commands;

use App\Enums\PlaceKind;
use App\Exceptions\MapFailed;
use App\Models\City;
use App\Services\Places\ImportFromMap;
use Illuminate\Console\Command;

/**
 * Run by hand, for a new city or when the map has changed.
 */
class ImportPlaces extends Command
{
    protected $signature = 'places:import {city : the name of the city, e.g. Одеса}';

    protected $description = 'Fill the directory of streets and landmarks of a city from OpenStreetMap';

    public function handle(ImportFromMap $import): int
    {
        $city = City::firstWhere('name', $this->argument('city'));
        if ($city?->osm_id === null) {
            $this->error($city === null
                ? "No city {$this->argument('city')}"
                : "{$city->name} has no number of its boundary in OpenStreetMap, see CitySeeder");

            return self::FAILURE;
        }

        foreach ([PlaceKind::Street, PlaceKind::Landmark] as $kind) {
            try {
                $result = $import->run($city, $kind);
            } catch (MapFailed $e) {
                $this->error("{$e->getMessage()} The {$kind->value}s in the directory stay as they were.");

                return self::FAILURE;
            }

            $this->info("{$city->name}: {$kind->value}s added {$result->added}, updated {$result->kept}, not on the map any more {$result->missing}");
        }

        $twins = $city->places()->where('kind', PlaceKind::Street)->select('name')->groupBy('name')->havingRaw('count(*) > 1')->pluck('name');
        if ($twins->isNotEmpty()) {
            $this->line("Several streets with one name: {$twins->implode(', ')}");
        }

        return self::SUCCESS;
    }
}
