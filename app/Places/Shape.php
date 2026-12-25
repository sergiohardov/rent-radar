<?php

namespace App\Places;

/**
 * Where a place is: lines of points, each a latitude and a longitude.
 */
final readonly class Shape
{
    private const METRES_IN_DEGREE = 111_320;

    /**
     * @param  list<list<array{float, float}>>  $lines
     */
    public function __construct(
        public array $lines,
    ) {}

    public function join(self $other): self
    {
        return new self([...$this->lines, ...$other->lines]);
    }

    /**
     * In metres, between the two nearest points. The points of a street are at its turns and
     * crossings, so on a long straight part it may be some tens of metres more than it is.
     */
    public function distanceTo(self $other): float
    {
        $nearest = INF;
        foreach ($this->points() as [$lat, $lng]) {
            // A degree of longitude is shorter the further from the equator. In a city the Earth is flat
            $width = cos(deg2rad($lat));

            foreach ($other->points() as [$otherLat, $otherLng]) {
                $nearest = min($nearest, ($lat - $otherLat) ** 2 + (($lng - $otherLng) * $width) ** 2);
            }
        }

        return sqrt($nearest) * self::METRES_IN_DEGREE;
    }

    /**
     * @return list<array{float, float}>
     */
    private function points(): array
    {
        return array_merge(...$this->lines);
    }
}
