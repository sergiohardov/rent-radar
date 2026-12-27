<?php

namespace App\Services\Descriptions;

use App\Enums\PlaceKind;
use App\Services\Places\Shape;

/**
 * A place in the words of the person, and which one of the directory it is.
 */
final readonly class MentionedPlace
{
    /** When the person says "near" and not how far */
    public const NEAR_METRES = 1000;

    /**
     * @param  string|null  $within  a larger place named with it: one street name may be in two districts
     * @param  bool  $wanted  false: the person does not want to live there
     * @param  int|null  $placeId  the place in the directory, null while it is not clear or there is no such
     * @param  bool  $isSettled  true: found for sure, chosen by the person, or they go on without it
     * @param  array<int, string>  $options  places it may be, for the person to choose from: the id => how to call it
     * @param  bool  $isAlike  the names of the options are only alike, there is no such one
     * @param  int|null  $radius  how far from it may the flat be, in metres
     * @param  list<string>  $streets  of a block: the streets around it
     * @param  Shape|null  $shape  of a block or a point: they are not in the directory
     */
    public function __construct(
        public string $mention,
        public ?string $within,
        public bool $wanted,
        public PlaceKind $kind = PlaceKind::District,
        public ?int $placeId = null,
        public bool $isSettled = false,
        public array $options = [],
        public bool $isAlike = false,
        public ?int $radius = null,
        public array $streets = [],
        public ?Shape $shape = null,
    ) {}

    /**
     * A point on the map, the person has sent it instead of a name.
     */
    public static function point(string $mention, Shape $shape, int $radius): self
    {
        return new self($mention, null, true, PlaceKind::Point, isSettled: true, radius: $radius, shape: $shape);
    }

    /**
     * Whether the directory has places with exactly this name.
     */
    public function isKnown(): bool
    {
        return $this->options !== [] && ! $this->isAlike;
    }

    /**
     * @param  int|null  $placeId  null: the person goes on without it, unless it has a shape
     */
    public function settled(?int $placeId, ?Shape $shape = null): self
    {
        return $this->with(['placeId' => $placeId, 'shape' => $shape, 'isSettled' => true, 'options' => [], 'isAlike' => false]);
    }

    /**
     * @param  array<int, string>  $options
     */
    public function unclear(array $options, bool $isAlike): self
    {
        return $this->with(['placeId' => null, 'isSettled' => false, 'options' => $options, 'isAlike' => $isAlike]);
    }

    /**
     * A landmark has it even when the person says nothing of a distance, and a district needs none.
     */
    public function withoutUsualRadius(): self
    {
        return $this->radius === self::NEAR_METRES ? $this->with(['radius' => null]) : $this;
    }

    /**
     * @param  array<string, mixed>  $changes  by the names of the properties
     */
    private function with(array $changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }
}
