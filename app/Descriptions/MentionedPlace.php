<?php

namespace App\Descriptions;

/**
 * A place in the words of the person. Which street or district it is, the code finds later.
 */
final readonly class MentionedPlace
{
    /**
     * @param  string|null  $within  a larger place named with it: one street name may be in two districts
     * @param  bool  $wanted  false: the person does not want to live there
     */
    public function __construct(
        public string $mention,
        public ?string $within,
        public bool $wanted,
    ) {}
}
