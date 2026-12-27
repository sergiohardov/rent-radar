<?php

namespace App\Services\Places;

use NumberFormatter;

/**
 * "Сорок третя перлина" is "43 перлина": sites write the number of a complex in words, people in digits.
 */
final class NumberWords
{
    /** The library knows no ordinal numbers in Ukrainian: "перша", "першої" */
    private const UKRAINIAN_ORDINALS = [
        1 => 'перш', 2 => 'друг', 3 => 'трет', 4 => 'четверт', 5 => 'пят', 6 => 'шост', 7 => 'сьом', 8 => 'восьм',
        9 => 'девят', 10 => 'десят', 11 => 'одинадцят', 12 => 'дванадцят', 13 => 'тринадцят', 14 => 'чотирнадцят',
        15 => 'пятнадцят', 16 => 'шістнадцят', 17 => 'сімнадцят', 18 => 'вісімнадцят', 19 => 'девятнадцят',
        20 => 'двадцят', 30 => 'тридцят', 40 => 'сороков', 50 => 'пятдесят', 60 => 'шістдесят', 70 => 'сімдесят',
        80 => 'вісімдесят', 90 => 'девяност',
    ];

    private const ENDINGS = ['ий', 'ій', 'а', 'я', 'е', 'є', 'ого', 'ього', 'ої', 'ьої', 'у', 'ю'];

    /** @var array<string, int>|null */
    private static ?array $values = null;

    /**
     * @param  list<string>  $words  in lower case
     * @return list<string>
     */
    public static function toDigits(array $words): array
    {
        $result = [];
        $tens = null;

        foreach ($words as $word) {
            $value = self::values()[self::withoutApostrophe($word)] ?? null;

            // "сорок" and "третя" are one number, "сорок" and "сорок" are two
            if ($tens !== null && $value !== null && $value < 10) {
                $result[array_key_last($result)] = (string) ($tens + $value);
                $tens = null;

                continue;
            }

            $result[] = $value === null ? $word : (string) $value;
            $tens = $value !== null && $value >= 20 ? $value : null;
        }

        return $result;
    }

    /**
     * Both languages in all their cases, up to 99.
     *
     * @return array<string, int>
     */
    private static function values(): array
    {
        if (self::$values !== null) {
            return self::$values;
        }

        $values = [];
        foreach (['uk', 'ru'] as $language) {
            $formatter = new NumberFormatter($language, NumberFormatter::SPELLOUT);
            foreach (array_filter(explode(';', (string) $formatter->getTextAttribute(NumberFormatter::PUBLIC_RULESETS))) as $ruleset) {
                $formatter->setTextAttribute(NumberFormatter::DEFAULT_RULESET, $ruleset);
                foreach (array_keys(self::UKRAINIAN_ORDINALS) as $number) {
                    $values[self::withoutApostrophe((string) $formatter->format($number))] ??= $number;
                }
            }
        }

        foreach (self::UKRAINIAN_ORDINALS as $number => $stem) {
            foreach (self::ENDINGS as $ending) {
                $values[$stem.$ending] ??= $number;
            }
        }

        return self::$values = $values;
    }

    private static function withoutApostrophe(string $word): string
    {
        return str_replace(["'", '’', 'ʼ'], '', $word);
    }
}
