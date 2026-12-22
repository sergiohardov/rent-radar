<?php

namespace App\Sources;

/**
 * A listing site. Each site is one class; adding a site does not change how listings are processed.
 */
interface ListingSource
{
    /**
     * Rental flats of one city, newest first, fetched lazily page by page: the
     * reader stops whenever it has enough, and the pages after that are never
     * requested. A listing its owner has not finished yet is left out until it is ready.
     *
     * @param  array<string, mixed>  $params  how this site names the city, e.g. DIM.RIA's state_id and city_id
     * @return iterable<RawListing>
     */
    public function fetch(array $params): iterable;
}
