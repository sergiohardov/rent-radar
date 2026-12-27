<?php

namespace App\Services\Places;

/**
 * Where a place is: lines of points, each a latitude and a longitude. A single point is a line too.
 */
final readonly class Shape
{
    private const METRES_IN_DEGREE = 111_320;

    /** A straight street has points only at its ends, so more of them are put between */
    private const STEP_METRES = 50;

    /** Two streets nearer than this meet: an avenue has a line for each side */
    private const MEET_METRES = 40;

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

    /**
     * The block between streets: the points where they meet are its corners. It may be open on one
     * side: "between Канатна, Пантелеймонівська and Рішельєвська", the first and the last do not meet.
     *
     * @param  list<self>  $streets
     * @return self|null null when they make no block
     */
    public static function between(array $streets): ?self
    {
        $corners = [];
        $meets = array_fill(0, count($streets), []);
        foreach ($streets as $i => $street) {
            foreach (array_slice($streets, $i + 1, preserve_keys: true) as $j => $other) {
                [$metres, $corner] = $street->nearest($other);
                if ($metres <= self::MEET_METRES) {
                    $corners[] = $meets[$i][] = $meets[$j][] = $corner;
                }
            }
        }

        // Streets with one corner stand at the open side
        $open = array_keys(array_filter($meets, fn (array $corners) => count($corners) === 1));
        if (count($streets) < 3 || in_array([], $meets, true) || ! in_array(count($open), [0, 2], true)) {
            return null;
        }

        if ($open !== []) {
            [$one, $other] = $open;
            $corners[] = $end = $streets[$one]->furthestFrom($meets[$one][0]);
            // To the same side as the first one goes
            $corners[] = $streets[$other]->nearest(self::point(...$end))[1];
        }

        // Around the middle one after another, otherwise the sides would cross
        $middle = [array_sum(array_column($corners, 0)) / count($corners), array_sum(array_column($corners, 1)) / count($corners)];
        usort($corners, fn (array $one, array $other) => atan2($one[0] - $middle[0], $one[1] - $middle[1]) <=> atan2($other[0] - $middle[0], $other[1] - $middle[1]));

        return new self([[...$corners, $corners[0]]]);
    }

    public function join(self $other): self
    {
        return new self([...$this->lines, ...$other->lines]);
    }

    /**
     * In metres, between the two nearest points.
     */
    public function distanceTo(self $other): float
    {
        return $this->nearest($other)[0];
    }

    /**
     * @return bool|null null when only a part of it is as near as that: a long street goes on
     */
    public function isWithin(int $metres, self $other): ?bool
    {
        $points = $other->points();

        return self::allOrNone(array_map(fn (array $point) => self::toNearest($point, $points) <= $metres, $this->points()));
    }

    /**
     * @param  self  $area  one closed line
     * @return bool|null null when only a part of it is inside
     */
    public function isInside(self $area): ?bool
    {
        $sides = [];
        foreach ($area->lines[0] as $i => $end) {
            if ($i > 0) {
                $sides[] = [$area->lines[0][$i - 1], $end];
            }
        }

        return self::allOrNone(array_map(function (array $point) use ($sides) {
            // A ray to the east crosses the sides an odd number of times from inside
            $crossed = array_filter($sides, function (array $side) use ($point) {
                [[$lat, $lng], [$endLat, $endLng]] = $side;

                return ($lat > $point[0]) !== ($endLat > $point[0])
                    && $point[1] < ($endLng - $lng) * ($point[0] - $lat) / ($endLat - $lat) + $lng;
            });

            return count($crossed) % 2 === 1;
        }, $this->points()));
    }

    /**
     * @param  list<bool>  $answers
     */
    private static function allOrNone(array $answers): ?bool
    {
        return in_array(true, $answers, true) ? (in_array(false, $answers, true) ? null : true) : false;
    }

    /**
     * @return array{float, array{float, float}} the metres and the point of this one
     */
    private function nearest(self $other): array
    {
        $points = $other->points();
        $nearest = [INF, [0.0, 0.0]];
        foreach ($this->points() as $point) {
            $metres = self::toNearest($point, $points);
            if ($metres < $nearest[0]) {
                $nearest = [$metres, $point];
            }
        }

        return $nearest;
    }

    /**
     * @param  array{float, float}  $point
     * @return array{float, float}
     */
    private function furthestFrom(array $point): array
    {
        $points = $this->points();
        usort($points, fn (array $one, array $other) => self::toNearest($other, [$point]) <=> self::toNearest($one, [$point]));

        return $points[0];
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
