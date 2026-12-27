<?php

namespace App\Services\Places;

use App\Exceptions\MapFailed;
use App\Models\City;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use JsonMachine\Exception\JsonMachineException;
use JsonMachine\Items;
use JsonMachine\JsonDecoder\ExtJsonDecoder;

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

    /** What people name when they say where they want to live */
    private const LANDMARKS = [
        '"leisure"="park"',
        '"railway"="station"',
        '"amenity"~"^(bus_station|marketplace|university)$"',
        '"shop"="mall"',
        '"natural"="beach"',
    ];

    /** The coast has no name on the map */
    private const SEA = ['Море', 'Берег моря', 'Морской берег', 'Узбережжя', 'Побережье', 'Пляж', 'Чорне море', 'Черное море'];

    /** A coast this near to the boundary of a city is its own */
    private const COAST_METRES = 1000;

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

        return $this->ask("area({$area})->.city; way[\"highway\"~\"^({$roads})$\"][\"name\"](area.city); out tags geom;")
            ?: throw new MapFailed('OpenStreetMap has found nothing.');
    }

    /**
     * Parks, stations, markets, universities, malls, beaches and the sea.
     *
     * @return list<FoundPlace>
     *
     * @throws MapFailed
     */
    public function landmarks(City $city): array
    {
        $area = self::AREA + $city->osm_id;

        $kinds = implode(' ', array_map(fn (string $tag) => "nwr[{$tag}][\"name\"](area.city);", self::LANDMARKS));
        $landmarks = $this->ask("area({$area})->.city; ({$kinds}); out geom;");

        $metres = self::COAST_METRES;
        $coast = $this->ask("rel({$city->osm_id})->.city; way(around.city:{$metres})[\"natural\"=\"coastline\"]; out geom;");
        if ($coast !== []) {
            $lines = array_merge(...array_map(fn (FoundPlace $way) => $way->shape->lines, $coast));
            $landmarks[] = new FoundPlace(self::SEA[0], self::SEA, new Shape($lines));
        }

        return $landmarks;
    }

    /**
     * A way has a line, a node is a point, and a relation is made of ways.
     *
     * @param  array<string, mixed>  $found
     */
    private function shape(array $found): Shape
    {
        $line = fn (array $points) => array_map(
            fn (array $point) => [round($point['lat'], self::DECIMALS), round($point['lon'], self::DECIMALS)],
            array_values($points),
        );

        $lines = match (true) {
            isset($found['geometry']) => [$line($found['geometry'])],
            isset($found['lat']) => [$line([$found])],
            default => array_values(array_map($line, array_filter(array_column($found['members'] ?? [], 'geometry')))),
        };

        if ($lines === []) {
            // Made of something else: at least the middle of it, a place without a point is nowhere
            $bounds = $found['bounds'];
            $lines = [$line([['lat' => ($bounds['minlat'] + $bounds['maxlat']) / 2, 'lon' => ($bounds['minlon'] + $bounds['maxlon']) / 2]])];
        }

        return new Shape($lines);
    }

    /**
     * "name:ru", "old_name:uk:2012-2024", but not "name:en": nobody looks for a flat by it.
     *
     * @param  array<string, string>  $tags
     * @return list<string>
     */
    private function names(array $tags): array
    {
        $names = [trim($tags['name'] ?? '')];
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
     * @return list<FoundPlace>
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

        $body = $response->body();

        // Out of time or memory it still answers 200, with a part of the data and this remark at the end
        if (preg_match('/"remark":\s*"([^"]*)/', substr($body, -1000), $remark) === 1) {
            throw new MapFailed("OpenStreetMap has not finished: {$remark[1]}");
        }

        try {
            $places = [];
            // One after another: all the streets of Київ as arrays do not fit into the memory of the hosting
            foreach (Items::fromString($body, ['pointer' => '/elements', 'decoder' => new ExtJsonDecoder(true)]) as $found) {
                $tags = $found['tags'] ?? [];
                $places[] = new FoundPlace(trim($tags['name'] ?? ''), $this->names($tags), $this->shape($found));
            }

            return $places;
        } catch (JsonMachineException $e) {
            throw new MapFailed('OpenStreetMap gives an unexpected answer.', previous: $e);
        }
    }
}
