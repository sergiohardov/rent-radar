<?php

namespace App\Console\Commands;

use App\Enums\PlaceKind;
use App\Enums\SourceName;
use App\Exceptions\UnexpectedResponse;
use App\Models\City;
use App\Models\Listing;
use App\Services\Places\FindPlaces;
use App\Services\Places\PlaceName;
use App\Services\Sources\DimRia\DimRiaComplexes;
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

    /** The sites that name a complex and a district from their own lists. OLX has a list of boroughs only */
    public const NAMED_BY = [SourceName::DimRia, SourceName::Lun];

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
        $this->info('From the saved listings: '.$this->addFromListings($city));

        return self::SUCCESS;
    }

    /**
     * The catalogue has only what is being sold: in Київ it knows a third of the complexes people rent
     * in. The rest are named in listings, with the street.
     *
     * @return int how many are added
     */
    private function addFromListings(City $city): int
    {
        $directory = app(FindPlaces::class);
        $named = Listing::whereBelongsTo($city)->whereIn('source', self::NAMED_BY)->whereNotNull('complex')->get(['complex', 'street'])->groupBy('complex');

        $added = 0;
        foreach ($named as $name => $listings) {
            $name = (string) $name;
            if (PlaceName::of($name)->words === [] || $directory->find($city, $name, PlaceKind::Complex, withHidden: true)->isSure) {
                continue;
            }

            // One owner may be mistaken in the street, most are not
            $street = $listings->pluck('street')->filter()->countBy()->sortDesc()->keys()->first();
            $city->places()->create(['kind' => PlaceKind::Complex, 'name' => $name, 'street' => $street])->addName($name);
            $added++;
        }

        return $added;
    }
}
