<?php

namespace App\Services\Sources;

use App\Enums\SourceName;

/**
 * Names a listing by the site it was first published on: "olx:944852868". ЛУН repeats the listings
 * of OLX and DIM.RIA, which the bot reads itself too. Both have one key, so a flat does not come twice.
 */
final class OriginalKey
{
    /** OLX writes the id of a listing in its links with these digits: 944852868 is 11Vwoo. They are not quite in order */
    private const OLX_DIGITS = '0123456789abcdefghijklmnopqrstuwvxyzABCDEFGHIJKLMNOPQRSTUWVXYZ';

    public static function of(SourceName $source, string $externalId): string
    {
        return "{$source->value}:{$externalId}";
    }

    /**
     * @return string|null null when it is a link to a site the bot does not read itself
     */
    public static function fromUrl(string $url): ?string
    {
        return match (true) {
            preg_match('~^https://(?:www\.)?olx\.ua/.*-ID([0-9a-zA-Z]{1,9})\.html~', $url, $match) === 1 => self::of(SourceName::Olx, self::olxId($match[1])),
            preg_match('~^https://dom\.ria\.com/.*-(\d+)\.html~', $url, $match) === 1 => self::of(SourceName::DimRia, $match[1]),
            default => null,
        };
    }

    private static function olxId(string $code): string
    {
        $id = 0;
        foreach (str_split($code) as $digit) {
            $id = $id * strlen(self::OLX_DIGITS) + (int) strpos(self::OLX_DIGITS, $digit);
        }

        return (string) $id;
    }
}
