<?php

namespace App\Services\Places;

/**
 * Where a place is: lines of points, each a latitude and a longitude. A single point is a line too.
 */
final readonly class Shape
{
    public const METRES_IN_DEGREE = 111_320;

    /** A straight street has points only at its ends, so more of them are put between */
    private const STEP_METRES = 50;

    /**
     * @param  list<list<array{float, float}>>  $lines
     */
    public function __construct(
        public array $lines,
    ) {}

    public static function point(float $lat, float $lng): self
    {
        return new self([[[$lat, $lng]]]);
    }

    public function join(self $other): self
    {
        return new self([...$this->lines, ...$other->lines]);
    }

    /**
     * Between two points, without making shapes of them: around one flat there are up to two thousand.
     *
     * @param  array{float, float}  $point
     * @param  array{float, float}  $other
     */
    public static function metres(array $point, array $other): float
    {
        return self::toNearest($point, [$other]);
    }

    /**
     * In metres, between the two nearest points.
     */
    public function distanceTo(self $other): float
    {
        $points = $other->points();

        return min([INF, ...array_map(fn (array $point) => self::toNearest($point, $points), $this->points())]);
    }

    /**
     * @return bool|null null when only a part of it is as near as that: a long street goes on
     */
    public function isWithin(int $metres, self $other): ?bool
    {
        $points = $other->points();
        $answers = array_map(fn (array $point) => self::toNearest($point, $points) <= $metres, $this->points());

        return in_array(true, $answers, true) ? (in_array(false, $answers, true) ? null : true) : false;
    }

    /**
     * @param  array{float, float}  $point
     * @param  list<array{float, float}>  $points
     * @return float in metres
     */
    private static function toNearest(array $point, array $points): float
    {
        // A degree of longitude is shorter the further from the equator. In a city the Earth is flat
        $width = cos(deg2rad($point[0]));
        $nearest = INF;
        foreach ($points as [$lat, $lng]) {
            $nearest = min($nearest, ($lat - $point[0]) ** 2 + (($lng - $point[1]) * $width) ** 2);
        }

        return sqrt($nearest) * self::METRES_IN_DEGREE;
    }

    /**
     * @return list<array{float, float}>
     */
    private function points(): array
    {
        $points = [];
        foreach ($this->lines as $line) {
            foreach ($line as $i => $point) {
                if ($i > 0) {
                    array_push($points, ...self::pointsBetween($line[$i - 1], $point));
                }
                $points[] = $point;
            }
        }

        return $points;
    }

    /**
     * @param  array{float, float}  $from
     * @param  array{float, float}  $to
     * @return list<array{float, float}>
     */
    private static function pointsBetween(array $from, array $to): array
    {
        $steps = (int) (self::toNearest($from, [$to]) / self::STEP_METRES);

        $points = [];
        for ($step = 1; $step <= $steps; $step++) {
            $part = $step / ($steps + 1);
            $points[] = [$from[0] + ($to[0] - $from[0]) * $part, $from[1] + ($to[1] - $from[1]) * $part];
        }

        return $points;
    }
}
