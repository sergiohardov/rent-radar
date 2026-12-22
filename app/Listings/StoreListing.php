<?php

namespace App\Listings;

use App\Jobs\MatchListing;
use App\Models\City;
use App\Models\Listing;
use App\Sources\RawListing;
use Illuminate\Support\Facades\DB;

/**
 * Saves a listing the first time it is read and queues its check against the
 * searches. A listing read again is left as it is.
 */
final class StoreListing
{
    /**
     * @return bool whether the listing is new
     */
    public function store(RawListing $raw, City $city): bool
    {
        $key = ['source' => $raw->source, 'external_id' => $raw->externalId];
        if (Listing::where($key)->exists()) {
            return false;
        }

        // The queue lives in the same database: either both the listing and its job are saved
        // or neither. A listing without a job would never be checked, as it is new only once
        return DB::transaction(function () use ($key, $raw, $city) {
            // The unique source + external_id pair stops a second row even if two runs race here
            $listing = Listing::createOrFirst($key, [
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
            ]);

            if ($listing->wasRecentlyCreated) {
                MatchListing::dispatch($listing);
            }

            return $listing->wasRecentlyCreated;
        });
    }
}
