<?php

namespace App\Services\Listings;

/**
 * "Long-term" rent by the sea often ends before summer, or the price is only for
 * winter. This finds where a listing says so and quotes it: whether it is about
 * the term or the price is for the person to read.
 */
final class RentalTerm
{
    /**
     * "До літа", "до 15 травня", "до 5.06.2027", "на зимовий сезон". The opposite,
     * "без виселення на літо", does not match: it says "на", not "до".
     */
    private const PHRASE = '/(?<![а-яіїєґ])(?<!не\s)(?:
        до\s+(?:(?:початку|середини|кінця|начала|середины|конца)\s+)?(?:\d{1,2}(?:-?\w{1,3})?\s+)?
            (?:літа|лета|квітня|апреля|травня|мая|червня|июня)
        |до\s+\d{1,2}[.\/]\s?(?:0[4-6]|[4-6](?=[.\/]\s?\d))(?:[.\/]\s?(?:20)?\d{2})?(?!\d)
        |на\s+(?:зимовий|зимний)\s+(?:сезон|період|период)
    )(?![а-яіїєґ])/iux';

    /** A sentence ends at a new line, "|", or a mark followed by a capital letter or nothing */
    private const SENTENCE_END = '(?:[.!?‼️]+(?=\s+[\p{Lu}\d]|\s*$)|[|\n])';

    private const MAX_LENGTH = 80;

    public function quote(?string ...$texts): ?string
    {
        foreach (array_filter($texts) as $text) {
            if (preg_match(self::PHRASE, $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            [$phrase, $offset] = $match[0];
            $before = preg_split('/'.self::SENTENCE_END.'/u', substr($text, 0, $offset)) ?: [''];
            $after = preg_split('/'.self::SENTENCE_END.'/u', substr($text, $offset + strlen($phrase)), 2) ?: [''];

            return $this->shorten($this->oneLine(end($before)), $this->oneLine($phrase), $this->oneLine($after[0]));
        }

        return null;
    }

    /**
     * Keeps the phrase and as many whole words around it as fit.
     */
    private function shorten(string $before, string $phrase, string $after): string
    {
        // Two places are left for the dots
        $room = self::MAX_LENGTH - mb_strlen($phrase) - 2;
        $afterRoom = max(intdiv($room, 2), $room - mb_strlen($before));
        $beforeRoom = $room - min($afterRoom, mb_strlen($after));

        if (mb_strlen($after) > $afterRoom) {
            $after = preg_replace('/\s*\S*$/u', '', mb_substr($after, 0, $afterRoom + 1)).'…';
        }
        if (mb_strlen($before) > $beforeRoom) {
            $before = '…'.preg_replace('/^\S*\s*/u', '', mb_substr($before, -$beforeRoom - 1));
        }

        return trim($before.$phrase.$after);
    }

    private function oneLine(string $text): string
    {
        return (string) preg_replace('/\s+/u', ' ', $text);
    }
}
