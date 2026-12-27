<?php

namespace App\Services\Sources\Lun;

use App\Contracts\ListingSource;
use App\Enums\SourceName;
use App\Exceptions\UnexpectedResponse;
use App\Services\Sources\FoundListing;
use App\Services\Sources\RawListing;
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

    /** @return list<FoundListing> */
    public function page(int $geoId, int $page): array
    {
        $response = $this->http->requestFromUkraine()->timeout(8)
            ->get(self::URL, self::QUERY + ['geo_id' => $geoId, 'page' => $page])->throw();
        $items = $response->json('data');
        if (! is_array($items) || ! array_is_list($items) || (! $items && $page === 1)) {
            throw UnexpectedResponse::from(SourceName::Lun, $response);
        }
        $list = [];
        foreach ($items as $item) {
            if (! is_numeric($item['id'] ?? null) || ($item['section_id'] ?? 2) !== 2) {
                throw UnexpectedResponse::from(SourceName::Lun, $response);
            }
            $list[] = new FoundListing((string) $item['id'], fn () => $this->mapper->map($item), isWhole: true);
        }

        return $list;
    }

    /** Null is reserved for a confirmed withdrawal. */
    public function check(string $id, int $seconds): ?RawListing
    {
        $response = $this->http->requestFromUkraine()->timeout($seconds)
            ->get(self::URL.'/'.rawurlencode($id), ['lang' => 'uk']);
        if ($response->status() === 400 && $response->json('error.message') === 'Realty not found') {
            return null;
        }
        $data = $response->throw()->json('data');
        if ((string) ($data['id'] ?? '') !== $id || ! is_int($data['section_id'] ?? null)) {
            throw UnexpectedResponse::from(SourceName::Lun, $response);
        }

        return $data['section_id'] === 2 ? $this->mapper->map($data) : null;
    }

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
            $items = $this->page($geoId, $page);
            yield from $items;
            if ($items === [] || $page >= 99) {
                return;
            }
        }
    }
}
