<?php

namespace App\Descriptions;

use App\Places\PlaceKind;

/**
 * A place in the words of the person, and which one of the directory it is.
 */
final readonly class MentionedPlace
{
    /**
     * @param  string|null  $within  a larger place named with it: one street name may be in two districts
     * @param  bool  $wanted  false: the person does not want to live there
     * @param  int|null  $placeId  the place in the directory, null while it is not clear or there is no such
     * @param  bool  $isSettled  true: found for sure, chosen by the person, or they go on without it
     * @param  array<int, string>  $options  places it may be, for the person to choose from: the id => how to call it
     * @param  bool  $isAlike  the names of the options are only alike, there is no such one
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
    ) {}

    public function isLookedFor(): bool
    {
        return $this->wanted && $this->kind->isInDirectory();
    }

    public function needsAnswer(): bool
    {
        return $this->isLookedFor() && ! $this->isSettled;
    }

    /**
     * Whether the directory has places with exactly this name.
     */
    public function isKnown(): bool
    {
        return $this->options !== [] && ! $this->isAlike;
    }

    /**
     * @param  int|null  $placeId  null: the person goes on without it
     */
    public function settled(?int $placeId): self
    {
        return new self($this->mention, $this->within, $this->wanted, $this->kind, $placeId, isSettled: true);
    }

    /**
     * @param  array<int, string>  $options
     */
    public function unclear(array $options, bool $isAlike): self
    {
        return new self($this->mention, $this->within, $this->wanted, $this->kind, options: $options, isAlike: $isAlike);
    }
}
