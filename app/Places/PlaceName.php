<?php

namespace App\Places;

/**
 * The name of a street in a simple form, so that "вул. Ріхтера Святослава" and
 * "вулиця Святослава Ріхтера" are the same. The kind of the street is apart:
 * "вулиця Нафтовиків" and "провулок Нафтовиків" are two places.
 */
final readonly class PlaceName
{
    /** How the kinds are written, in both languages. Spaces around a word are checked in kind() */
    private const KINDS = [
        'street' => ['вулиця', 'вул', 'улица', 'ул'],
        'lane' => ['провулок', 'пров', 'переулок', 'пер'],
        'avenue' => ['проспект', 'просп', 'пр-т'],
        'boulevard' => ['бульвар', 'бульв', 'бул', 'б-р'],
        'square' => ['площа', 'площадь', 'пл'],
        'road' => ['дорога', 'дор', 'шосе', 'шоссе'],
        'descent' => ['узвіз', 'спуск'],
        'dead end' => ['тупик', 'туп'],
        'line' => ['лінія', 'линия'],
        'alley' => ['алея', 'аллея'],
    ];

    private function __construct(
        public string $normalized,
        public ?string $kind,
    ) {}

    public static function of(string $name): self
    {
        $name = mb_strtolower($name);
        // "Кузнецова" and "Кузнєцова" are one surname
        $name = strtr($name, ['ё' => 'е', 'є' => 'е', 'ґ' => 'г', '’' => "'", 'ʼ' => "'", '`' => "'", '‘' => "'"]);
        // "1-ша" and "1-я" are "1"
        $name = (string) preg_replace('/(\d+)-(?!т\b)\p{L}{1,3}\b/u', '$1', $name);
        $words = preg_split("/[^\p{L}\p{N}'-]+/u", $name, flags: PREG_SPLIT_NO_EMPTY) ?: [];

        $kind = null;
        $rest = [];
        foreach ($words as $word) {
            $wordKind = self::kind($word);
            if ($wordKind !== null) {
                $kind ??= $wordKind;
            } elseif (preg_match('/^\p{L}$/u', $word) !== 1) {
                // A single letter is an initial: "В.Змієнка"
                $rest[] = $word;
            }
        }

        // People and sites put the first name before or after
        sort($rest);

        return new self(implode(' ', $rest), $kind);
    }

    private static function kind(string $word): ?string
    {
        foreach (self::KINDS as $kind => $words) {
            if (in_array($word, $words, true)) {
                return $kind;
            }
        }

        return null;
    }
}
