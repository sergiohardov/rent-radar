<?php

namespace Tests\Fakes;

use App\Contracts\ListingSource;
use App\Enums\SourceName;
use App\Services\Sources\FoundListing;
use App\Services\Sources\RawListing;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;

/**
 * A site with the given listing ids, newest first. Feed params steer it:
 * "fail_at" throws before that position, as a site that stops answering, with
 * the text of "error"; "too_long_at" gives a listing the database cannot hold;
 * "unfinished" lists the ids whose owners are still filling them in.
 */
final class FakeListingSource implements ListingSource
{
    /** How many listings were handed out: the reader stops early, the rest is never asked for */
    public int $served = 0;

    /** How many of them were read, each a separate request on a real site */
    public int $cards = 0;

    /**
     * @param  list<int>  $ids
     * @param  int  $secondsEach  how long reading each listing takes, to spend a time budget
     */
    public function __construct(
        private readonly array $ids,
        private readonly int $secondsEach = 0,
    ) {}

    /**
     * Ids from $from down to 1, newest first.
     */
    public static function newestFrom(int $from, int $secondsEach = 0): self
    {
        return new self(range($from, 1), $secondsEach);
    }

    public function fetch(array $params): Generator
    {
        foreach ($this->ids as $position => $id) {
            if ($position === ($params['fail_at'] ?? null)) {
                throw new ConnectionException($params['error'] ?? 'cURL error 28: Operation timed out');
            }

            $this->served++;

            yield new FoundListing((string) $id, fn () => in_array($id, $params['unfinished'] ?? [], true)
                ? null
                : $this->read($id, address: $position === ($params['too_long_at'] ?? null) ? str_repeat('я', 300) : null));
        }
    }

    private function read(int $id, ?string $address): RawListing
    {
        $this->cards++;
        if ($this->secondsEach > 0) {
            Carbon::setTestNow(now()->addSeconds($this->secondsEach));
        }

        return new RawListing(SourceName::DimRia, (string) $id, "https://example.test/{$id}", ['id' => $id], address: $address);
    }
}
