<?php

namespace App\Places;

use App\Models\City;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;

/**
 * Reads places of a city from OpenStreetMap through Overpass, a public server that answers
 * questions about the map. Only an import asks it, never a listing or a person in the bot.
 */
final class OpenStreetMap
{
    private const URL = 'https://overpass-api.de/api/interpreter';

    /** A run on the hosting lasts up to 60 seconds, the rest is for saving */
    private const TIMEOUT_SECONDS = 45;

    /** Overpass makes an area of a boundary and gives it this number plus its own */
    private const AREA = 3_600_000_000;

    /** Named paths, stops and service roads are not what people call a street */
    private const ROADS = 'residential|living_street|unclassified|tertiary|secondary|primary|trunk|pedestrian';

    /** Where the map keeps the names of a place, each with a language or a time after a colon */
    private const NAME_TAGS = ['name', 'official_name', 'short_name', 'loc_name', 'alt_name', 'old_name'];

    /** Tenths of a metre, the map is not more exact */
    private const DECIMALS = 6;

    public function __construct(
        private readonly Factory $http,
    ) {}

    /**
     * One street is many pieces here: from crossing to crossing, or where the surface changes.
     *
     * @return list<FoundPlace>
     *
     * @throws MapFailed
     */
    public function streetPieces(City $city): array
    {
        $area = self::AREA + $city->osm_id;
        $roads = self::ROADS;

        $pieces = $this->ask("area({$area})->.city; way[\"highway\"~\"^({$roads})$\"][\"name\"](area.city); out tags geom;");

        return array_map(fn (array $way) => new FoundPlace(
            trim($way['tags']['name']),
            $this->names($way['tags']),
            new Shape([array_map(
                fn (array $point) => [round($point['lat'], self::DECIMALS), round($point['lon'], self::DECIMALS)],
                array_values($way['geometry']),
            )]),
        ), $pieces);
    }

    /**
     * "name:ru", "old_name:uk:2012-2024", but not "name:en": nobody looks for a flat by it.
     *
     * @param  array<string, string>  $tags
     * @return list<string>
     */
    private function names(array $tags): array
    {
        $names = [trim($tags['name'])];
        foreach ($tags as $tag => $value) {
            $details = explode(':', $tag);
            $isName = in_array(array_shift($details), self::NAME_TAGS, true);

            if ($isName && array_all($details, fn (string $detail) => preg_match('/^(uk|ru|[\d-]+)$/', $detail) === 1)) {
                // Renamed twice: "Церковна вулиця;вулиця Салтикова-Щедріна"
                array_push($names, ...array_map(trim(...), explode(';', $value)));
            }
        }

        return array_values(array_unique(array_filter($names, fn (string $name) => $name !== '')));
    }

    /**
     * @return non-empty-list<array<string, mixed>>
     *
     * @throws MapFailed
     */
    private function ask(string $query): array
    {
        $timeout = self::TIMEOUT_SECONDS - 5;

        try {
            $response = $this->http
                // Without a name the server answers 406
                ->withUserAgent('apartment-search-bot')
                ->timeout(self::TIMEOUT_SECONDS)
                ->asForm()
                ->post(self::URL, ['data' => "[out:json][timeout:{$timeout}]; {$query}"]);
        } catch (ConnectionException $e) {
            throw new MapFailed("OpenStreetMap does not answer: {$e->getMessage()}", previous: $e);
        }

        if ($response->failed()) {
            throw new MapFailed("OpenStreetMap answers {$response->status()}, it is often busy: try again later.");
        }

        // Out of time or memory it still answers 200, with a part of the data and this remark
        $remark = $response->json('remark');
        if ($remark !== null) {
            throw new MapFailed("OpenStreetMap has not finished: {$remark}");
        }

        return $response->json('elements') ?: throw new MapFailed('OpenStreetMap has found nothing.');
    }
}
