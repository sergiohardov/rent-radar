<?php

namespace App\Ai;

/**
 * Whether a model has really read what it quotes.
 */
final class Quote
{
    public static function isIn(string $quote, string $text): bool
    {
        $quote = self::words($quote);

        return $quote !== '' && str_contains(' '.self::words($text).' ', " {$quote} ");
    }

    /**
     * Only the words: models change the case, the marks, the spaces and drop emoji.
     */
    private static function words(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
    }
}
