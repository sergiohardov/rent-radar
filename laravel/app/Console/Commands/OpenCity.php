<?php

namespace App\Console\Commands;

use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Feed;
use Database\Seeders\CitySeeder;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\LandmarkSeeder;
use Illuminate\Console\Command;

/**
 * Run by hand once for a new city, after a line about it has been added to CitySeeder. On the hosting the
 * city is closed until then: people would name streets the bot does not know. Safe to run again.
 */
class OpenCity extends Command
{
    protected $signature = 'cities:open
        {city : the name of the city, e.g. Одеса}
        {slug : the same city in the address of the catalogue of DIM.RIA, e.g. odessa}';

    protected $description = 'Fill the directory of places of a new city and let people search in it';

    public function handle(): int
    {
        foreach ([CitySeeder::class, DistrictSeeder::class, LandmarkSeeder::class] as $seeder) {
            $this->callSilently('db:seed', ['--class' => $seeder, '--force' => true]);
        }

        $name = $this->argument('city');
        $isDone = $this->call('places:import', ['city' => $name]) === self::SUCCESS
            && $this->call('places:import-complexes', ['city' => $name, 'slug' => $this->argument('slug')]) === self::SUCCESS;
        if (! $isDone) {
            $this->error("{$name} is not opened. If a site has not answered, run this again in a few minutes.");

            return self::FAILURE;
        }

        $city = City::where('name', $name)->sole();
        $feeds = $city->feeds->filter(fn (Feed $feed) => $feed->source->isReachable());
        $feeds->each(fn (Feed $feed) => $feed->update(['enabled' => true]));

        $places = $city->places()->toBase()->selectRaw('kind, COUNT(*) AS places')->groupBy('kind')->pluck('places', 'kind');
        $counts = collect([PlaceKind::Street, PlaceKind::Landmark, PlaceKind::District, PlaceKind::Complex])
            ->map(fn (PlaceKind $kind) => ($places[$kind->value] ?? 0).' '.($kind === PlaceKind::Complex ? 'complexes' : "{$kind->value}s"));
        $this->info("{$name} is open: {$counts->implode(', ')}. Reads: {$feeds->map(fn (Feed $feed) => $feed->source->label())->implode(', ')}");

        return self::SUCCESS;
    }
}
