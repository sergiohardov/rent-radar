<?php

namespace App\Sources;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;

/**
 * The HTTP client every source adapter gets: what is common to all sites
 * lives here, so adapters do not change when it does.
 */
final class SourceHttp
{
    /**
     * A hosting run lasts up to 60 seconds: one hung site must not take all of it.
     */
    private const TIMEOUT_SECONDS = 15;

    public function __construct(
        private readonly Factory $http,
    ) {}

    public function request(): PendingRequest
    {
        return $this->http->timeout(self::TIMEOUT_SECONDS)->acceptJson();
    }
}
