<?php

namespace App\Services\Sources;

use App\Enums\Currency;
use App\Enums\SourceName;
use Carbon\CarbonImmutable;

/**
 * A listing as any source adapter returns it, the same shape for every site.
 * Null means the site does not say: nothing is guessed.
 */
final readonly class RawListing
{
    /**
     * @param  array<string, mixed>  $raw  the site's own payload, kept to map it again if the adapter was wrong
     * @param  string|null  $street  without the house, in the words of the site
     * @param  string|null  $district  in the words of the site, a large or a small one
     * @param  string|null  $complex  the residential complex, in the words of the site
     * @param  list<string>  $details  what the site keeps apart from the text, in words: "Без тварин"
     * @param  list<string>  $photoUrls  the main photo first
     * @param  bool|null  $isOwner  false: a realtor
     * @param  float|null  $latitude  the point of the house on the map of the site, with $longitude or not at all
     * @param  string|null  $originalKey  see OriginalKey, null when it is no copy of a listing from another site
     */
    public function __construct(
        public SourceName $source,
        public string $externalId,
        public string $url,
        public array $raw,
        public ?string $title = null,
        public ?string $description = null,
        public ?string $address = null,
        public ?int $price = null,
        public ?Currency $currency = null,
        public ?int $rooms = null,
        public ?int $floor = null,
        public ?int $floorsTotal = null,
        public ?float $area = null,
        public ?CarbonImmutable $publishedAt = null,
        public array $photoUrls = [],
        public array $details = [],
        public ?string $street = null,
        public ?string $district = null,
        public ?string $complex = null,
        public ?bool $isOwner = null,
        public ?string $originalKey = null,
        public ?CarbonImmutable $actualizedAt = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
    ) {}
}
