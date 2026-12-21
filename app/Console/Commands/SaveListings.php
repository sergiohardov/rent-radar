<?php

namespace App\Console\Commands;

use App\Listings\StoreListing;
use App\Models\City;
use App\Models\Feed;
use App\Sources\UnexpectedResponse;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * Reads every site of a city and saves the listings not seen before.
 */
class SaveListings extends Command
{
    protected $signature = 'listings:fetch
        {city : the city name, e.g. Одеса}
        {--limit=20 : how many listings to read from each site}';

    protected $description = 'Save fresh rental listings of a city from its sites';

    public function handle(StoreListing $store): int
    {
        $name = (string) $this->argument('city');

        $city = City::firstWhere('name', $name);
        if ($city === null) {
            $this->error("Unknown city [{$name}]. Known: ".City::orderBy('name')->pluck('name')->implode(', '));

            return self::FAILURE;
        }

        if ($city->feeds->isEmpty()) {
            $this->error("No sites are read in [{$name}]");

            return self::FAILURE;
        }

        foreach ($city->feeds as $feed) {
            if (! $this->read($feed, $city, $store)) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /**
     * Each listing is saved as soon as it is read, so a failure keeps what came before it.
     */
    private function read(Feed $feed, City $city, StoreListing $store): bool
    {
        $read = $new = 0;

        try {
            foreach (app($feed->source->adapter())->fetch($feed->params) as $listing) {
                $read++;
                $new += (int) $store->store($listing, $city);

                // the listings come lazily: stopping here means later pages are never requested
                if ($read >= (int) $this->option('limit')) {
                    break;
                }
            }
        } catch (RequestException|ConnectionException|UnexpectedResponse $e) {
            $this->error("{$feed->source->value}: ".class_basename($e).': '.$e->getMessage());

            return false;
        } finally {
            $this->info("{$feed->source->value}: {$read} read, {$new} new, ".($read - $new).' already saved');
        }

        return true;
    }
}
