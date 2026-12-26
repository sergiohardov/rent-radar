<?php

namespace App\Console\Commands;

use App\Models\City;
use App\Models\PlaceAlias;
use App\Places\PlaceKind;
use App\Places\PlaceName;
use App\Sources\DimRia\DimRiaComplexes;
use App\Sources\UnexpectedResponse;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;

/**
 * Run by hand, for a new city or when new complexes are built. Safe to run again: a complex
 * keeps its id, and those that are gone from the site stay.
 */
class ImportComplexes extends Command
{
    protected $signature = 'places:import-complexes
        {city : the name of the city, e.g. Одеса}
        {slug : the same city in the address of the catalogue of DIM.RIA, e.g. odessa}';

    protected $description = 'Fill the directory of residential complexes of a city from DIM.RIA';

    public function handle(DimRiaComplexes $catalogue): int
    {
        $city = City::firstWhere('name', $this->argument('city'));
        if ($city === null) {
            $this->error("No city {$this->argument('city')}");

            return self::FAILURE;
        }

        try {
            // Before the transaction: twenty pages take half a minute
            $complexes = $catalogue->all($this->argument('slug'));
        } catch (ConnectionException|RequestException|UnexpectedResponse $e) {
            $this->error("{$e->getMessage()} The directory stays as it was.");

            return self::FAILURE;
        }

        $added = DB::transaction(function () use ($city, $complexes) {
            $added = 0;
            foreach ($complexes as $name => $street) {
                $place = $city->places()->updateOrCreate(['kind' => PlaceKind::Complex, 'name' => $name], ['street' => $street]);
                PlaceAlias::firstOrCreate(
                    ['place_id' => $place->id, 'normalized' => PlaceName::of($name)->normalized()],
                    ['name' => $name],
                );
                $added += (int) $place->wasRecentlyCreated;
            }

            return $added;
        });

        $this->info("{$city->name}: complexes added {$added}, updated ".(count($complexes) - $added));

        return self::SUCCESS;
    }
}
