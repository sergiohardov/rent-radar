<?php

namespace App\Services\Sources\Olx;

use App\Contracts\ListingSource;
use App\Enums\SourceName;
use App\Exceptions\UnexpectedResponse;
use App\Services\Sources\FoundListing;
use App\Services\Sources\SourceHttp;
use Generator;
use InvalidArgumentException;

/**
 * OLX through the endpoint of its own pages, no key needed. The list has the listings whole,
 * so there is no request for each one.
 */
final class OlxSource implements ListingSource
{
    private const URL = 'https://www.olx.ua/api/v1/offers/';

    /** The site refuses a longer page */
    private const PAGE_SIZE = 50;

    private const QUERY = [
        'category_id' => 1760,             // long-term rent of flats
        'sort_by' => 'created_at:desc',    // published or raised
    ];

    public function __construct(
        private readonly SourceHttp $http,
        private readonly OlxListingMapper $mapper,
    ) {}

    /**
     * @param  array<string, mixed>  $params  region_id and city_id, e.g. 9 and 62 for Odesa
     * @return Generator<int, FoundListing>
     */
    public function fetch(array $params): Generator
    {
        // Not inside the generator, which runs only when it is read
        $regionId = $params['region_id'] ?? null;
        $cityId = $params['city_id'] ?? null;
        if (! is_int($regionId) || ! is_int($cityId)) {
            throw new InvalidArgumentException('OLX needs region_id and city_id as numbers.');
        }

        return $this->listings(['region_id' => $regionId, 'city_id' => $cityId]);
    }

    /**
     * @param  array{region_id: int, city_id: int}  $city
     * @return Generator<int, FoundListing>
     */
    private function listings(array $city): Generator
    {
        for ($offset = 0; ; $offset += self::PAGE_SIZE) {
            $response = $this->http->requestFromUkraine()
                // The site refuses PHP with HTTP/1.1, whatever else is in the request
                ->withOptions(['version' => 2.0])
                ->get(self::URL, self::QUERY + $city + ['offset' => $offset, 'limit' => self::PAGE_SIZE])
                ->throw();

            $offers = $response->json('data');
            if (! is_array($offers)) {
                throw UnexpectedResponse::from(SourceName::Olx, $response);
            }

            // Paid ones stand between the new ones on every page, and they are old
            $promoted = $response->json('metadata.source.promoted') ?? [];

            foreach ($offers as $place => $offer) {
                if (! in_array($place, $promoted, true)) {
                    yield new FoundListing(
                        (string) $offer['id'],
                        fn () => ($offer['status'] ?? 'active') === 'active' ? $this->mapper->map($offer) : null,
                        isWhole: true,
                    );
                }
            }

            if ($response->json('links.next') === null) {
                return;
            }
        }
    }
}
