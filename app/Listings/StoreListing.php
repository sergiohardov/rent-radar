<?php

namespace App\Listings;

use App\Jobs\MatchListing;
use App\Models\City;
use App\Models\Listing;
use App\Sources\OriginalKey;
use App\Sources\RawListing;
use App\Sources\SourceName;
use Illuminate\Support\Facades\DB;

/**
 * Saves a listing the first time it is read and queues its check against the
 * searches. A listing read again is left as it is.
 */
final class StoreListing
{
    public function isSaved(SourceName $source, string $externalId): bool
    {
        return Listing::where('source', $source)->where('external_id', $externalId)->exists();
    }

    /**
     * @return bool whether the listing is new
     */
    public function store(RawListing $raw, City $city): bool
    {
        // The queue lives in the same database: either both the listing and its job are saved
        // or neither. A listing without a job would never be checked, as it is new only once
        return DB::transaction(function () use ($raw, $city) {
            // The unique source + external_id pair stops a second row, even if two runs race here
            $listing = Listing::createOrFirst(['source' => $raw->source, 'external_id' => $raw->externalId], [
                'city_id' => $city->id,
                'original_key' => $raw->originalKey ?? OriginalKey::of($raw->source, $raw->externalId),
                'url' => $raw->url,
                'title' => $raw->title,
                'description' => $raw->description,
                'address' => $raw->address,
                'street' => $raw->street,
                'district' => $raw->district,
                'complex' => $raw->complex,
                'details' => $raw->details,
                'price' => $raw->price,
                'currency' => $raw->currency,
                'rooms' => $raw->rooms,
                'floor' => $raw->floor,
                'floors_total' => $raw->floorsTotal,
                'area' => $raw->area,
                'is_owner' => $raw->isOwner,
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
