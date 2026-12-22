<?php

namespace App\Sources\DimRia;

use App\Sources\ListingSource;
use App\Sources\RawListing;
use App\Sources\SourceHttp;
use App\Sources\SourceName;
use App\Sources\UnexpectedResponse;
use Generator;
use InvalidArgumentException;

/**
 * DIM.RIA through the site's own endpoints, no key needed: the search gives
 * listing ids, newest first, and each listing is a separate card request.
 */
final class DimRiaSource implements ListingSource
{
    private const SEARCH_URL = 'https://dom.ria.com/node/searchEngine/v2/';

    private const CARD_URL = 'https://dom.ria.com/realty/data/';

    private const PAGE_SIZE = 20;

    private const QUERY = [
        'category' => 1,      // flats
        'realty_type' => 2,
        'operation' => 3,     // long-term rent
        'sort' => 'created_at',
    ];

    public function __construct(
        private readonly SourceHttp $http,
        private readonly DimRiaListingMapper $mapper,
    ) {}

    /**
     * @param  array<string, mixed>  $params  state_id and city_id, e.g. 12 and 12 for Odesa
     * @return Generator<int, RawListing>
     */
    public function fetch(array $params): Generator
    {
        // Checked here, not inside the generator: a generator runs only when read,
        // so a missing city would otherwise go unnoticed until the first listing
        $stateId = $params['state_id'] ?? null;
        $cityId = $params['city_id'] ?? null;

        if (! is_int($stateId) || ! is_int($cityId)) {
            throw new InvalidArgumentException('DIM.RIA needs state_id and city_id as numbers.');
        }

        return $this->listings(['state_id' => $stateId, 'city_id' => $cityId]);
    }

    /**
     * @param  array{state_id: int, city_id: int}  $city
     * @return Generator<int, RawListing>
     */
    private function listings(array $city): Generator
    {
        for ($page = 0; ; $page++) {
            $response = $this->http->request()
                ->get(self::SEARCH_URL, self::QUERY + $city + ['page' => $page, 'limit' => self::PAGE_SIZE])
                ->throw();

            $ids = $response->json('items');
            if (! is_array($ids)) {
                throw UnexpectedResponse::from(SourceName::DimRia, $response);
            }

            foreach ($ids as $id) {
                $card = $this->card((int) $id);
                if ($card !== null) {
                    yield $this->mapper->map($card);
                }
            }

            // a short page is the last one
            if (count($ids) < self::PAGE_SIZE) {
                return;
            }
        }
    }

    /**
     * @return array<string, mixed>|null null when there is nothing to read: the listing was
     *                                   removed after the search or its owner is still filling it in
     */
    private function card(int $id): ?array
    {
        $response = $this->http->request()->get(self::CARD_URL.$id, ['lang_id' => 4]); // Ukrainian

        if ($response->notFound()) {
            return null;
        }

        $card = $response->throw()->json();
        if (! is_array($card) || ! isset($card['realty_id'])) {
            throw UnexpectedResponse::from(SourceName::DimRia, $response);
        }

        // The search shows a listing before it is published: no price, rooms or text yet.
        // It keeps its place in the list, so a later poll reads it once it is ready
        return ($card['is_not_ready_to_publish'] ?? 0) === 1 ? null : $card;
    }
}
