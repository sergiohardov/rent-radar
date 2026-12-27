<?php

namespace App\Services\Listings;

use App\Enums\SourceName;
use App\Jobs\MatchListing;
use App\Models\City;
use App\Models\Listing;
use App\Services\Sources\OriginalKey;
use App\Services\Sources\RawListing;
use Illuminate\Support\Facades\DB;

/**
 * Saves a listing the first time it is read and queues its check against the searches. When it is
 * read again and has changed, the searches that have not got its card are checked once more.
 */
final class StoreListing
{
    /** The model has read these: when they change, its answers are old */
    private const TEXT = ['title', 'description', 'address', 'details'];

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
                'raw' => $raw->raw,
                ...$this->fields($raw),
            ]);

            if ($listing->wasRecentlyCreated) {
                MatchListing::dispatch($listing);
            }

            return $listing->wasRecentlyCreated;
        });
    }

    /**
     * Raised without a change it only gets the new time: the flat is still free, see listings:prune.
     */
    public function update(RawListing $raw): void
    {
        DB::transaction(function () use ($raw) {
            $listing = Listing::where('source', $raw->source)->where('external_id', $raw->externalId)->lockForUpdate()->sole();
            $listing->fill($this->fields($raw));

            // The time and the links to the photos decide nothing
            if (! $listing->isDirty(array_diff(array_keys($this->fields($raw)), ['published_at', 'photo_urls', 'url']))) {
                Listing::whereKey($listing->id)->update(['published_at' => $listing->published_at]);

                return;
            }

            if ($listing->isDirty(self::TEXT)) {
                $listing->text_places = null;
                $listing->answers()->delete();
            }
            $listing->fill(['raw' => $raw->raw])->save();

            // A sent card stays: one flat is one card. The rest were decided by what is no longer true
            $listing->decisions()->whereNull('sent_at')->delete();
            MatchListing::dispatch($listing);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(RawListing $raw): array
    {
        return [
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
            // Laravel writes a date as it is, without changing its zone, and the base keeps UTC
            'published_at' => $raw->publishedAt?->utc(),
        ];
    }
}
