<?php

namespace App\Contracts;

use App\Services\Sources\FoundListing;

/**
 * A listing site. Each site is one class; adding a site does not change how listings are processed.
 */
interface ListingSource
{
    /**
     * Rental flats of one city, newest first, fetched lazily page by page: the
     * reader stops whenever it has enough, and the pages after that are never
     * requested. Each listing comes with its id, the reader decides whether to read it.
     *
     * @param  array<string, mixed>  $params  how this site names the city, e.g. DIM.RIA's state_id and city_id
     * @return iterable<FoundListing>
     */
    public function fetch(array $params): iterable;
}
