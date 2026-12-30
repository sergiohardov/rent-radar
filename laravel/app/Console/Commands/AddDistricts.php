<?php

namespace App\Console\Commands;

use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Listing;
use App\Services\Places\FindPlaces;
use App\Services\Places\PlaceName;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * The seeder knows the boroughs of a city and the names people use, but not every small district. A site
 * takes them from its own list, so the ones it names in listings are added as they are. Safe to run again.
 */
class AddDistricts extends Command
{
    protected $signature = 'places:add-districts';

    protected $description = 'Add to the directory the small districts named in saved listings';

    public function handle(FindPlaces $directory): int
    {
        // Without its boroughs in the directory a borough would be taken for a small district, and flats
        // inside it would be rejected
        $cities = City::whereHas('places', fn (Builder $places) => $places->where('is_borough', true))->orderBy('name')->get();

        foreach ($cities as $city) {
            $added = $this->add($city, $directory);
            if ($added === []) {
                continue;
            }

            $line = "{$city->name}: districts added ".count($added).': '.implode(', ', $added);
            $this->info($line);
            Log::info($line);
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function add(City $city, FindPlaces $directory): array
    {
        $named = Listing::whereBelongsTo($city)->whereIn('source', ImportComplexes::NAMED_BY)
            ->whereNotNull('district')->distinct()->orderBy('district')->pluck('district');

        $added = [];
        foreach ($named as $name) {
            if (PlaceName::of($name)->words === [] || $directory->findSure($city, $name, PlaceKind::District, withHidden: true)->isSure) {
                continue;
            }

            $city->places()->create(['kind' => PlaceKind::District, 'name' => $name])->addName($name);
            $added[] = $name;
        }

        return $added;
    }
}
