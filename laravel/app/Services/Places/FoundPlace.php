<?php

namespace App\Services\Places;

/**
 * A place from outside, not saved yet.
 */
final readonly class FoundPlace
{
    /**
     * @param  list<string>  $names  all of them, the main one is the first
     */
    public function __construct(
        public string $name,
        public array $names,
        public Shape $shape,
    ) {}

    /**
     * Another piece of the same street. It may know a name the first one does not.
     */
    public function join(self $other): self
    {
        return new self(
            $this->name,
            array_values(array_unique([...$this->names, ...$other->names])),
            $this->shape->join($other->shape),
        );
    }
}
