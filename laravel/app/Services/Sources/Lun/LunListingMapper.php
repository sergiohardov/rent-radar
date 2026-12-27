<?php

namespace App\Services\Sources\Lun;

use App\Enums\Currency;
use App\Enums\SourceName;
use App\Services\Sources\OriginalKey;
use App\Services\Sources\RawListing;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * One item of flatfy.ua /api/realties → RawListing.
 */
final class LunListingMapper
{
    private const PHOTO_URL = 'https://market-images.lunstatic.net/lun-ua/1280/960/images/';

    private const PETS = [
        'yes' => 'Можна з тваринами',
        'some' => 'Можна з деякими тваринами',
        'no' => 'Без тварин',
    ];

    private const WORKS_WITHOUT_POWER = [
        'autonomy_water' => 'вода',
        'autonomy_heat' => 'опалення',
        'autonomy_lift' => 'ліфт',
        'autonomy_net' => 'інтернет',
    ];

    /**
     * @param  array<string, mixed>  $item
     */
    public function map(array $item): RawListing
    {
        $places = $this->places($item);
        // The site the listing was taken from: its own page there has the phone
        $url = $this->text($item['url_raw'] ?? null) ?? "https://lun.ua/uk/realty/{$item['id']}";

        return new RawListing(
            source: SourceName::Lun,
            externalId: (string) $item['id'],
            url: $url,
            raw: $item,
            title: $this->text($item['header'] ?? null),
            description: $this->text($item['text'] ?? null),
            address: $this->address($places),
            price: is_numeric($item['price'] ?? null) ? (int) round((float) $item['price']) : null,
            currency: Currency::tryFrom((string) ($item['currency'] ?? '')),
            rooms: $this->int($item['room_count'] ?? null),
            floor: $this->int($item['floor'] ?? null),
            floorsTotal: $this->int($item['floor_count'] ?? null),
            area: is_numeric($item['area_total'] ?? null) ? (float) $item['area_total'] : null,
            publishedAt: $this->time($item['insert_time'] ?? null),
            photoUrls: $this->photoUrls($item),
            details: $this->details($item),
            street: $places['street'] ?? null,
            // "Аркадія" says more than "Приморський", and there is often both
            district: $places['microdistrict'] ?? $places['district'] ?? null,
            complex: $places['residential_complex'] ?? null,
            isOwner: is_bool($item['is_owner'] ?? null) ? $item['is_owner'] : null,
            originalKey: OriginalKey::fromUrl($url),
        );
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, string> by the kind of the place
     */
    private function places(array $item): array
    {
        $places = [];
        foreach (is_array($item['geo_entities'] ?? null) ? $item['geo_entities'] : [] as $entity) {
            $name = $this->text($entity['name'] ?? null);
            if ($name !== null) {
                $places[(string) ($entity['type'] ?? '')] ??= $name;
            }
        }

        return $places;
    }

    /**
     * "вулиця Краснова, 1-Б · ЖК KADORR City · Суднобудівний сел."
     *
     * @param  array<string, string>  $places
     */
    private function address(array $places): ?string
    {
        $parts = array_filter([
            implode(', ', array_filter([$places['street'] ?? null, isset($places['street']) ? $places['house'] ?? null : null])),
            $places['residential_complex'] ?? null,
            $places['microdistrict'] ?? $places['district'] ?? null,
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * What the form of the first site says. The text often does not repeat it.
     *
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    private function details(array $item): array
    {
        // Only what works: "false" is often said of a thing the owner has not mentioned
        $works = array_filter(self::WORKS_WITHOUT_POWER, fn (string $field) => ($item[$field] ?? null) === true, ARRAY_FILTER_USE_KEY);

        return array_values(array_filter([
            ($item['is_owner'] ?? null) === true ? 'Від власника' : null,
            self::PETS[$item['pets_allowed_full'] ?? ''] ?? null,
            $works !== [] ? 'Працює без світла: '.implode(', ', $works) : null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    private function photoUrls(array $item): array
    {
        $images = is_array($item['images'] ?? null) ? $item['images'] : [];

        return array_values(array_map(
            fn (int|string $id) => self::PHOTO_URL."{$id}.jpg",
            array_filter(array_column($images, 'image_id')),
        ));
    }

    /**
     * With an offset: "2026-12-26T13:56:35+00:00". Anything else is unknown.
     */
    private function time(mixed $value): ?CarbonImmutable
    {
        try {
            return is_string($value) ? CarbonImmutable::createFromFormat(DATE_ATOM, $value) : null;
        } catch (InvalidFormatException) {
            return null;
        }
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
