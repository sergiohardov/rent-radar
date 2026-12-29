<?php

namespace App\Services\Sources\DimRia;

use App\Enums\Currency;
use App\Enums\SourceName;
use App\Services\Sources\RawListing;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * A dom.ria.com card (/realty/data/{id}) → RawListing.
 */
final class DimRiaListingMapper
{
    private const CURRENCIES = [
        'грн' => Currency::Uah,
        '$' => Currency::Usd,
        '€' => Currency::Eur,
    ];

    /**
     * @param  array<string, mixed>  $card
     */
    public function map(array $card): RawListing
    {
        [$latitude, $longitude] = $this->point($card);

        return new RawListing(
            source: SourceName::DimRia,
            externalId: (string) $card['realty_id'],
            // Without the full address the site redirects from the short one
            url: 'https://dom.ria.com/uk/'.($this->text($card['beautiful_url'] ?? null) ?? "realty-{$card['realty_id']}.html"),
            raw: $card,
            // DIM.RIA has no title; the description comes in Ukrainian and Russian
            description: $this->text($card['description_uk'] ?? null) ?? $this->text($card['description'] ?? null),
            address: $this->address($card),
            price: $this->int($card['price'] ?? null),
            currency: self::CURRENCIES[$card['currency_type'] ?? ''] ?? null,
            rooms: $this->int($card['rooms_count'] ?? null),
            floor: $this->int($card['floor'] ?? null),
            floorsTotal: $this->int($card['floors_count'] ?? null),
            area: is_numeric($card['total_square_meters'] ?? null) ? (float) $card['total_square_meters'] : null,
            actualizedAt: $this->kyivTime($card['actualized_at'] ?? null),
            publishedAt: $this->kyivTime($card['publishing_date'] ?? null),
            photoUrls: $this->photoUrls($card),
            details: $this->details($card),
            street: $this->text($card['street_name_uk'] ?? null) ?? $this->text($card['street_name'] ?? null),
            district: $this->text($card['district_name_uk'] ?? null) ?? $this->text($card['district_name'] ?? null),
            complex: $this->text($card['user_newbuild_name_uk'] ?? null) ?? $this->text($card['user_newbuild_name'] ?? null),
            latitude: $latitude,
            longitude: $longitude,
        );
    }

    /**
     * "вул. Генуезька, 1 · Аркадія"
     *
     * @param  array<string, mixed>  $card
     */
    private function address(array $card): ?string
    {
        $street = $this->text($card['street_name_uk'] ?? null);
        $house = $this->text($card['building_number_str'] ?? null);

        $parts = array_filter([
            $street !== null && $house !== null ? "{$street}, {$house}" : $street,
            $this->text($card['district_name_uk'] ?? null),
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * Zeros stand for a point the owner has not set yet.
     *
     * @param  array<string, mixed>  $card
     * @return array{float, float}|array{null, null}
     */
    private function point(array $card): array
    {
        $latitude = $card['latitude'] ?? null;
        $longitude = $card['longitude'] ?? null;

        return is_numeric($latitude) && is_numeric($longitude) && (float) $latitude !== 0.0 && (float) $longitude !== 0.0
            ? [(float) $latitude, (float) $longitude]
            : [null, null];
    }

    /**
     * The marks the owner sets on the form. The text often does not repeat them.
     *
     * @param  array<string, mixed>  $card
     * @return list<string>
     */
    private function details(array $card): array
    {
        // "Тихий двір", "Укриття в будинку": the site gives them in words
        $highlights = is_array($card['secondaryUtp'] ?? null) ? $card['secondaryUtp'] : [];

        return array_values(array_filter([
            ($card['withAnimal'] ?? null) === true ? 'Можна з тваринами' : null,
            ($card['withoutAnimal'] ?? null) === true ? 'Без тварин' : null,
            ...array_map($this->text(...), array_values($highlights)),
        ]));
    }

    /**
     * Kyiv time without an offset, e.g. "2026-10-03 23:55:16". Anything else is unknown.
     */
    private function kyivTime(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value)) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $value, 'Europe/Kyiv');
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /**
     * The main photo, then the rest in the site's order. A file
     * "dom/photo/…/346345342.jpg" is served as …/346345342fl.jpg.
     *
     * @param  array<string, mixed>  $card
     * @return list<string>
     */
    private function photoUrls(array $card): array
    {
        $photos = is_array($card['photos'] ?? null) ? $card['photos'] : [];

        return array_values(collect($photos)
            ->sortBy('ordering')
            ->pluck('file')
            ->prepend($card['main_photo'] ?? null)
            ->filter(fn (mixed $file) => is_string($file) && $file !== '')
            ->unique()
            ->map(fn (string $file) => 'https://cdn.riastatic.com/photos/'.preg_replace('/\.jpg$/', 'fl.jpg', $file))
            ->all());
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
