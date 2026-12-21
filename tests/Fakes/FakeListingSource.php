<?php

namespace Tests\Fakes;

use App\Sources\ListingSource;
use App\Sources\RawListing;
use App\Sources\SourceName;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;

/**
 * A site with the given listing ids, newest first. Feed params steer it:
 * "fail_at" throws before that position, as a site that stops answering, with
 * the text of "error"; "too_long_at" gives a listing the database cannot hold.
 */
final class FakeListingSource implements ListingSource
{
    /** How many listings were handed out: the reader stops early, the rest is never asked for */
    public int $served = 0;

    /**
     * @param  list<int>  $ids
     * @param  int  $secondsEach  how long each listing takes, to spend a time budget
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

            if ($this->secondsEach > 0) {
                Carbon::setTestNow(now()->addSeconds($this->secondsEach));
            }

            $this->served++;

            yield new RawListing(
                SourceName::DimRia,
                (string) $id,
                "https://example.test/{$id}",
                ['id' => $id],
                address: $position === ($params['too_long_at'] ?? null) ? str_repeat('я', 300) : null,
            );
        }
    }
}
