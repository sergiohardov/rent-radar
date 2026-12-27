<?php

namespace App\Console\Commands;

use App\Models\City;
use App\Models\Place;
use App\Services\Places\FindPlaces;
use Illuminate\Console\Command;

/**
 * Shows how the bot will understand the name of a place.
 */
class FindPlace extends Command
{
    protected $signature = 'places:find
        {name : as people or sites write it, in quotes}
        {--city=Одеса : the name of the city}';

    protected $description = 'Find a place in the directory by any of its names';

    public function handle(FindPlaces $places): int
    {
        $city = City::firstWhere('name', $this->option('city'));
        if ($city === null) {
            $this->error("No city {$this->option('city')}");

            return self::FAILURE;
        }

        $found = $places->find($city, $this->argument('name'), withHidden: true);
        if ($found->places->isEmpty()) {
            $this->warn("Not in the directory: {$this->argument('name')}");

            return self::SUCCESS;
        }

        $this->info($found->isSure ? 'Found:' : 'Not in the directory, but these are alike:');
        $this->table(['Id', 'Kind', 'Place', 'Other names', 'On the map'], $found->places->map(function (Place $place) {
            [$lat, $lng] = $place->shape->lines[0][0] ?? [null, null];

            return [
                $place->id,
                $place->kind->value.($place->hidden_at !== null ? ', hidden' : ''),
                $place->name,
                $place->names->pluck('name')->reject($place->name)->implode(', '),
                $lat === null ? '' : "https://www.openstreetmap.org/?mlat={$lat}&mlon={$lng}#map=16/{$lat}/{$lng}",
            ];
        })->all());

        return self::SUCCESS;
    }
}
