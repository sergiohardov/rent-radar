<?php

namespace App\Listings;

use App\Models\City;
use App\Models\Listing;
use App\Sources\RawListing;

/**
 * Saves a listing the first time it is read. A listing read again is left as it is.
 */
final class StoreListing
{
    /**
     * @return bool whether the listing is new
     */
    public function store(RawListing $raw, City $city): bool
    {
        // The unique source + external_id pair stops a second row even if two runs race here
        $listing = Listing::firstOrCreate(
            ['source' => $raw->source, 'external_id' => $raw->externalId],
            [
                'city_id' => $city->id,
                'url' => $raw->url,
                'title' => $raw->title,
                'description' => $raw->description,
                'address' => $raw->address,
                'price' => $raw->price,
                'currency' => $raw->currency,
                'rooms' => $raw->rooms,
                'floor' => $raw->floor,
                'floors_total' => $raw->floorsTotal,
                'area' => $raw->area,
                'photo_urls' => $raw->photoUrls,
                'raw' => $raw->raw,
                // Laravel writes a date as it is, without changing its zone, and the base keeps UTC
                'published_at' => $raw->publishedAt?->utc(),
            ],
        );

        return $listing->wasRecentlyCreated;
    }
}
