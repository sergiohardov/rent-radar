<?php

namespace App\Services\Listings;

use App\Enums\SourceName;
use App\Jobs\MatchListing;
use App\Models\City;
use App\Models\Feed;
use App\Models\Listing;
use App\Services\Places\Neighbours;
use App\Services\Sources\OriginalKey;
use App\Services\Sources\RawListing;
use Illuminate\Support\Facades\DB;

/**
 * Saves a listing the first time it is read and queues its check against the searches. When it is
 * read again and has changed, the searches that have not got its card are checked once more.
 */
final class StoreListing
{
    /** Each site is read by a process of its own. When two of them save at once, the database may stop one */
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly Neighbours $neighbours,
    ) {}

    /** A complete listing from the second site is already a successful check. */
    public function fromList(Feed $feed, RawListing $raw, bool $initial = false): bool
    {
        return DB::transaction(function () use ($feed, $raw, $initial) {
            $listing = Listing::firstOrCreate(['source' => $raw->source, 'external_id' => $raw->externalId], [
                'city_id' => $feed->city_id, 'original_key' => $raw->originalKey ?? OriginalKey::of($raw->source, $raw->externalId),
                'raw' => [], 'url' => $raw->url, 'photo_urls' => [], 'status' => 'pending',
            ]);
            if ($listing->wasRecentlyCreated && ($initial || ! $feed->read_until_ids)) {
                $listing->forceFill(['created_at' => $feed->baseline_at])->save();
            }
            $this->checked($feed, $listing, $raw);

            return $listing->wasRecentlyCreated;
        }, self::ATTEMPTS);
    }

    public function checked(Feed $feed, Listing $card, ?RawListing $raw): void
    {
        DB::transaction(function () use ($feed, $card, $raw) {
            $listing = Listing::lockForUpdate()->findOrFail($card->id);
            $at = now()->startOfSecond();
            $previous = $listing->last_checked_at;
            $first = $previous === null;
            $returning = $listing->status === 'inactive';
            $listing->fill(['last_checked_at' => $at, 'check_failures' => 0, 'last_error' => null, 'requested_at' => null]);
            if ($raw === null) {
                $listing->fill(['status' => 'inactive', 'next_check_at' => null, 'inactive_at' => $listing->inactive_at ?? $at])->save();
                $listing->decisions()->whereNull('sent_at')->delete();

                return;
            }
            $changed = $this->fillFields($listing, $raw) || $returning;
            if ($changed && $previous && $feed->baseline_at && $previous->gte($feed->baseline_at)) {
                $listing->last_changed_at = $at;
            }
            $this->forgetAnswersIfTextChanged($listing);
            $listing->fill([
                'status' => 'active', 'inactive_at' => null,
                'next_check_at' => $listing->missing ? $at->copy()->addHour() : $at->copy()->addDay(),
                'actualized_at' => $raw->actualizedAt?->utc(),
                // Every day again: new flats come around
                'nearby_districts' => $this->neighbours->districtsAround($listing),
                'raw' => [],
            ])->save();
            if ($first || $changed) {
                $waiting = $listing->decisions()->whereNull('sent_at')->where('status', 'approved')->with('search')->get();
                $listing->decisions()->whereNull('sent_at')->delete();
                MatchListing::dispatchForEvent($listing, $feed->baseline_at);
                // A requested card may have changed during the final freshness check.
                // It still belongs to that page even if it predates the new search.
                foreach ($waiting as $decision) {
                    MatchListing::dispatch($listing, $decision->search_id, $decision->search->started_at?->getTimestamp());
                }
            }
        }, self::ATTEMPTS);
    }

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
        }, self::ATTEMPTS);
    }

    /**
     * Raised without a change it only gets the new time: the flat is still free, see listings:prune.
     */
    public function update(RawListing $raw): void
    {
        DB::transaction(function () use ($raw) {
            $listing = Listing::where('source', $raw->source)->where('external_id', $raw->externalId)->lockForUpdate()->sole();
            if (! $this->fillFields($listing, $raw)) {
                Listing::whereKey($listing->id)->update(['published_at' => $listing->published_at]);

                return;
            }

            $this->forgetAnswersIfTextChanged($listing);
            $listing->fill(['raw' => $raw->raw])->save();

            // A sent card stays: one flat is one card. The rest were decided by what is no longer true
            $listing->decisions()->whereNull('sent_at')->delete();
            MatchListing::dispatch($listing);
        }, self::ATTEMPTS);
    }

    /**
     * Fills the card and reports whether anything changed that a search may decide by. A point is not
     * that: the first reading gives one to every flat saved without it, and the whole city would be
     * matched and sent as changed.
     */
    private function fillFields(Listing $listing, RawListing $raw): bool
    {
        $fields = $this->fields($raw);
        $listing->fill($fields);

        return $listing->isDirty(array_diff(array_keys($fields), ['published_at', 'photo_urls', 'url', 'latitude', 'longitude']));
    }

    private function forgetAnswersIfTextChanged(Listing $listing): void
    {
        if ($listing->isDirty(Listing::TEXT)) {
            $listing->answers()->delete();
        }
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
            'latitude' => $raw->latitude,
            'longitude' => $raw->longitude,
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
