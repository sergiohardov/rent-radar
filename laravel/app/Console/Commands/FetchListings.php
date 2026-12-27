<?php

namespace App\Console\Commands;

use App\Enums\SourceName;
use App\Exceptions\UnexpectedResponse;
use App\Services\Sources\RawListing;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * Reads a site the way the poller will, and only prints: no database, no bot.
 */
class FetchListings extends Command
{
    protected $signature = 'sources:fetch
        {source : the site, e.g. dimria}
        {params* : how the site names the city, e.g. state_id=12 city_id=12 for Odesa on DIM.RIA}
        {--limit=10 : how many listings to read}';

    protected $description = 'Print fresh rental listings of a city from one site';

    public function handle(): int
    {
        $source = SourceName::tryFrom((string) $this->argument('source'));
        if ($source === null) {
            $known = implode(', ', array_column(SourceName::cases(), 'value'));
            $this->error("Unknown source [{$this->argument('source')}]. Known: {$known}");

            return self::FAILURE;
        }

        $params = $this->params();
        if ($params === null) {
            $this->error('Params go as name=value, e.g. city_id=12');

            return self::FAILURE;
        }

        $rows = [];
        try {
            foreach (app($source->adapter())->fetch($params) as $found) {
                $listing = $found->read();
                if ($listing === null) {
                    continue;
                }

                $rows[] = $this->row($listing);
                // the listings come lazily: stopping here means later pages are never requested
                if (count($rows) >= (int) $this->option('limit')) {
                    break;
                }
            }
        } catch (RequestException|ConnectionException|UnexpectedResponse $e) {
            $this->error("{$source->value}: ".class_basename($e).': '.$e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Published', 'Price', 'Rooms', 'Floor', 'Area', 'Address', 'Link'], $rows);

        return self::SUCCESS;
    }

    /**
     * "state_id=12" → ['state_id' => 12]; digits become numbers.
     *
     * @return array<string, int|string>|null null when a param has no value
     */
    private function params(): ?array
    {
        $params = [];
        foreach ((array) $this->argument('params') as $param) {
            [$name, $value] = array_pad(explode('=', (string) $param, 2), 2, null);
            if ($name === '' || $value === null || $value === '') {
                return null;
            }

            $params[$name] = ctype_digit($value) ? (int) $value : $value;
        }

        return $params;
    }

    /**
     * @return list<string>
     */
    private function row(RawListing $listing): array
    {
        $unknown = '?';

        return [
            $listing->publishedAt?->setTimezone('Europe/Kyiv')->format('d.m H:i') ?? $unknown,
            $listing->price !== null
                ? number_format($listing->price, thousands_separator: ' ').' '.($listing->currency->value ?? $unknown)
                : $unknown,
            (string) ($listing->rooms ?? $unknown),
            ($listing->floor ?? $unknown).'/'.($listing->floorsTotal ?? $unknown),
            $listing->area !== null ? "{$listing->area} m²" : $unknown,
            $listing->address ?? $unknown,
            $listing->url,
        ];
    }
}
