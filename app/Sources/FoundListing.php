<?php

namespace App\Sources;

use Closure;

/**
 * A listing met in a site's list: its id is known at once, the rest is read on
 * demand. A site may need a separate request for it, and a listing already
 * saved does not need one.
 */
final readonly class FoundListing
{
    /**
     * @param  Closure(): ?RawListing  $read
     */
    public function __construct(
        public string $externalId,
        private Closure $read,
    ) {}

    /**
     * @return RawListing|null null when there is nothing to read: the listing was removed
     *                         after the site listed it, or its owner has not finished it yet
     */
    public function read(): ?RawListing
    {
        return ($this->read)();
    }
}
