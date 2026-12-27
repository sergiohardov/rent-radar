<?php

namespace App\Services\Sources;

use GuzzleHttp\Psr7\Uri;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;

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

    /**
     * For a site that refuses addresses of other countries: through our relay in Ukraine, when there
     * is one. The adapter asks for the address of the site all the same.
     */
    public function requestFromUkraine(): PendingRequest
    {
        $relay = config('sources.relay.url');
        if (blank($relay)) {
            return $this->request();
        }

        $uri = new Uri($relay);
        $loopback = app()->isLocal() && $uri->getHost() === '127.0.0.1' && $uri->getScheme() === 'http';
        if (! $loopback && ($uri->getScheme() !== 'https' || $uri->getHost() === '')) {
            throw new InvalidArgumentException('An HTTPS relay URL is required.');
        }

        return $this->request()
            ->withoutRedirecting()
            // Not in the address: addresses get into logs and into the texts of errors
            ->withHeader('X-Relay-Key', (string) config('sources.relay.key'))
            ->withRequestMiddleware(fn (RequestInterface $request) => $request->withUri(
                new Uri($relay.'?url='.rawurlencode((string) $request->getUri())),
            ));
    }
}
