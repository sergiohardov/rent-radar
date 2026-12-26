<?php

namespace App\Console\Commands;

use App\Models\City;
use App\Places\PlaceKind;
use App\Sources\DimRia\DimRiaComplexes;
use App\Sources\UnexpectedResponse;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;

/**
 * Run by hand, for a new city or when new complexes are built. Safe to run again: a complex
 * keeps its id and what an admin has changed, and those that are gone from the site stay.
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
                $place = $city->places()->firstOrCreate(['kind' => PlaceKind::Complex, 'name' => $name]);
                // A street already saved stays: an admin may have corrected it
                $place->update(['street' => $place->street ?? $street]);
                $place->addName($name);
                $added += (int) $place->wasRecentlyCreated;
            }

            return $added;
        });

        $this->info("{$city->name}: complexes added {$added}, already saved ".(count($complexes) - $added));

        return self::SUCCESS;
    }
}
