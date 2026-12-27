<?php

namespace App\Services\Sources\Lun;

use App\Contracts\ListingSource;
use App\Enums\SourceName;
use App\Exceptions\UnexpectedResponse;
use App\Services\Sources\FoundListing;
use App\Services\Sources\SourceHttp;
use Generator;
use InvalidArgumentException;

/**
 * ЛУН through the endpoint of its own pages, no key needed. It collects the listings of other
 * sites and gives them whole in the list, so there is no request for each one.
 */
final class LunSource implements ListingSource
{
    private const URL = 'https://flatfy.ua/api/realties';

    private const QUERY = [
        'section_id' => 2,        // long-term rent of flats
        'lang' => 'uk',
        'sort' => 'insert_time',  // published or raised
    ];

    public function __construct(
        private readonly SourceHttp $http,
        private readonly LunListingMapper $mapper,
    ) {}

    /**
     * @param  array<string, mixed>  $params  geo_id, e.g. 10016589 for Odesa
     * @return Generator<int, FoundListing>
     */
    public function fetch(array $params): Generator
    {
        // Not inside the generator, which runs only when it is read
        $geoId = $params['geo_id'] ?? null;
        if (! is_int($geoId)) {
            throw new InvalidArgumentException('LUN needs geo_id as a number.');
        }

        return $this->listings($geoId);
    }

    /**
     * @return Generator<int, FoundListing>
     */
    private function listings(int $geoId): Generator
    {
        for ($page = 1; ; $page++) {
            $response = $this->http->requestFromUkraine()
                ->get(self::URL, self::QUERY + ['geo_id' => $geoId, 'page' => $page])
                ->throw();

            // A bot check comes as a web page: it must not look like a city without listings
            $items = $response->json('data');
            if (! is_array($items)) {
                throw UnexpectedResponse::from(SourceName::Lun, $response);
            }

            foreach ($items as $item) {
                yield new FoundListing((string) $item['id'], fn () => $this->mapper->map($item), isWhole: true);
            }

            if ($items === []) {
                return;
            }
        }
    }
}
