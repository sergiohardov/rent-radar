<?php

namespace App\Services\Sources\DimRia;

use App\Contracts\ListingSource;
use App\Enums\SourceName;
use App\Exceptions\UnexpectedResponse;
use App\Services\Sources\FoundListing;
use App\Services\Sources\RawListing;
use App\Services\Sources\SourceHttp;
use Generator;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use RuntimeException;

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
     * @return Generator<int, FoundListing>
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
     * @return Generator<int, FoundListing>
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
                yield new FoundListing((string) $id, fn () => $this->read((int) $id));
            }

            // a short page is the last one
            if (count($ids) < self::PAGE_SIZE) {
                return;
            }
        }
    }

    /**
     * Accept a snapshot only when every page agrees. Above 10,000 the site
     * truncates the result, so ask for disjoint sets of room counts.
     *
     * @param  array<string,mixed>  $params
     * @return list<int>
     */
    public function snapshot(array $params, Carbon $deadline): array
    {
        $this->fetch($params); // validate the city
        $city = array_intersect_key($params, array_flip(['state_id', 'city_id']));
        $first = $this->page($city, 0, $deadline);
        $total = $first['count'];
        $ids = [];
        // In Kyiv, 28.12.2026: 5301, 4602 and 4438
        $groups = $total > 10000 ? [['to' => 1], ['from' => 2, 'to' => 2], ['from' => 3]] : [[]];
        foreach ($groups as $rooms) {
            $query = $rooms ? $city + ['characteristic' => [209 => $rooms]] : $city;
            $batch = $rooms ? $this->page($query, 0, $deadline) : $first;
            $count = $batch['count'];
            if ($count > 10000) {
                throw new RuntimeException('DIM.RIA room group exceeds the page limit');
            }
            for ($page = 0; $page * 1000 < $count; $page++) {
                if ($page > 0) {
                    $batch = $this->page($query, $page, $deadline);
                }
                if ($batch['count'] !== $count || count($batch['items']) !== min(1000, $count - $page * 1000)) {
                    throw new RuntimeException('Incomplete DIM.RIA page');
                }
                foreach ($batch['items'] as $id) {
                    if (! is_int($id) || $id <= 0 || isset($ids[$id])) {
                        throw new RuntimeException('Invalid or repeated DIM.RIA id');
                    }
                    $ids[$id] = true;
                }
            }
        }
        if (count($ids) !== $total) {
            throw new RuntimeException('Incomplete DIM.RIA snapshot');
        }

        return array_keys($ids);
    }

    /**
     * @param  array<string,mixed>  $query
     * @return array{count:int,items:array<mixed>}
     */
    private function page(array $query, int $page, Carbon $deadline): array
    {
        $seconds = $deadline->getTimestamp() - now()->getTimestamp();
        if ($seconds < 1) {
            throw new RuntimeException('Out of time collecting DIM.RIA ids');
        }
        $response = $this->http->request()->timeout(min(10, $seconds))
            ->get(self::SEARCH_URL, self::QUERY + $query + ['page' => $page, 'limit' => 1000])->throw();
        $count = $response->json('count');
        $items = $response->json('items');
        if (! is_int($count) || $count < 1 || ! is_array($items) || ! array_is_list($items)) {
            throw new RuntimeException('Empty or malformed DIM.RIA snapshot');
        }

        return compact('count', 'items');
    }

    /** Null means that people do not see the flat on the site now. An unreadable card must be retried. */
    public function check(int $id, int $cityId, int $seconds): ?RawListing
    {
        $card = $this->http->request()->timeout($seconds)->get(self::CARD_URL.$id, ['lang_id' => 4])->throw()->json();
        if (($card['realty_id'] ?? null) !== $id) {
            throw new RuntimeException('Missing or unexpected DIM.RIA card id');
        }
        if (is_numeric($card['is_delete'] ?? null) && (int) $card['is_delete'] > 0) {
            return null;
        }
        // Its owner is still filling it in. While it is in the list, every snapshot has it read again,
        // and once it is ready it comes back as a returned one
        if (! empty($card['is_not_ready_to_publish'])) {
            return null;
        }
        foreach (['city_id', 'realty_type_id', 'advert_type_id'] as $key) {
            if (! is_int($card[$key] ?? null) || $card[$key] < 1) {
                throw new RuntimeException('Incomplete DIM.RIA card');
            }
        }
        if (! empty($card['is_delete'])) {
            throw new RuntimeException('Unconfirmed DIM.RIA card');
        }
        if ($card['city_id'] !== $cityId || $card['realty_type_id'] !== 2 || $card['advert_type_id'] !== 3) {
            return null;
        }

        return $this->complete($this->mapper->map($card));
    }

    /**
     * Every flat on the site has these. For a search an unknown field suits, so if the site renamed
     * the price, the whole city would look changed and go to people. Zero is its price not set yet.
     */
    private function complete(RawListing $listing): RawListing
    {
        $missing = array_keys(array_filter([
            'price' => ! $listing->price,
            'currency' => $listing->currency === null,
            'rooms' => $listing->rooms === null,
            'floor' => $listing->floor === null, // zero is the ground floor
            'area' => $listing->area === null,
        ]));
        if ($missing !== []) {
            throw new UnexpectedResponse('DIM.RIA card without '.implode(', ', $missing));
        }

        return $listing;
    }

    private function read(int $id): ?RawListing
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
        return ($card['is_not_ready_to_publish'] ?? 0) === 1 ? null : $this->mapper->map($card);
    }
}
