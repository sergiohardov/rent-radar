<?php

namespace App\Services\Sources\Olx;

use App\Enums\Currency;
use App\Enums\SourceName;
use App\Services\Sources\RawListing;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * One offer of olx.ua /api/v1/offers → RawListing.
 */
final class OlxListingMapper
{
    /** These have their own fields in a listing, the rest go to the marks of the site */
    private const FIELDS = ['price', 'number_of_rooms_string', 'floor', 'total_floors', 'total_area'];

    /**
     * @param  array<string, mixed>  $offer
     */
    public function map(array $offer): RawListing
    {
        $params = array_column(is_array($offer['params'] ?? null) ? $offer['params'] : [], null, 'key');
        $district = $this->text($offer['location']['district']['name'] ?? null);

        return new RawListing(
            source: SourceName::Olx,
            externalId: (string) $offer['id'],
            url: (string) $offer['url'],
            raw: $offer,
            title: $this->text($offer['title'] ?? null),
            description: $this->plainText($offer['description'] ?? null),
            // Only one of the few large ones: the street and the complex are in the text, if at all
            address: $district !== null ? "{$district} район" : null,
            price: $this->int($params['price']['value']['value'] ?? null),
            currency: Currency::tryFrom((string) ($params['price']['value']['currency'] ?? '')),
            // "2 кімнати": the key has the number in words
            rooms: (int) ($params['number_of_rooms_string']['value']['label'] ?? 0) ?: null,
            floor: $this->int($params['floor']['value']['key'] ?? null),
            floorsTotal: $this->int($params['total_floors']['value']['key'] ?? null),
            area: is_numeric($params['total_area']['value']['key'] ?? null) ? (float) $params['total_area']['value']['key'] : null,
            publishedAt: $this->time($offer['last_refresh_time'] ?? $offer['created_time'] ?? null),
            photoUrls: $this->photoUrls($offer),
            details: $this->details($params),
            district: $district,
        );
    }

    /**
     * The form of the site is long, and the text often does not repeat it: "Домашні улюбленці: Ні".
     *
     * @param  array<string, array<string, mixed>>  $params
     * @return list<string>
     */
    private function details(array $params): array
    {
        $details = [];
        foreach (array_diff_key($params, array_flip(self::FIELDS)) as $param) {
            $name = $this->text($param['name'] ?? null);
            // Not ticked: it is not said, and that is not "no"
            $value = $this->text($param['value']['label'] ?? null);

            if ($name !== null && $value !== null) {
                $details[] = $name === $value ? $name : "{$name}: {$value}";
            }
        }

        return $details;
    }

    /**
     * @param  array<string, mixed>  $offer
     * @return list<string>
     */
    private function photoUrls(array $offer): array
    {
        $photos = is_array($offer['photos'] ?? null) ? $offer['photos'] : [];

        return array_values(array_map(
            fn (string $link) => str_replace('{width}x{height}', '1280x960', $link),
            array_filter(array_column($photos, 'link')),
        ));
    }

    /**
     * The text comes as a web page: line breaks are tags.
     */
    private function plainText(mixed $html): ?string
    {
        if (! is_string($html)) {
            return null;
        }

        $text = html_entity_decode(strip_tags((string) preg_replace('~<br\s*/?>|</p>~i', "\n", $html)), ENT_QUOTES | ENT_HTML5);

        // The breaks come both as tags and as they are
        return $this->text(preg_replace(["/\h*\R\h*/u", "/\n{3,}/"], ["\n", "\n\n"], $text));
    }

    /**
     * With an offset: "2026-10-03T23:48:57+03:00". Anything else is unknown.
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
        return is_numeric($value) ? (int) round((float) $value) : null;
    }
}
