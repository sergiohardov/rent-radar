<?php

namespace App\Places;

use Transliterator;

/**
 * The name of a street or a district in a simple form, so that "вул. Ріхтера Святослава" and
 * "вулиця Святослава Ріхтера" are the same. The kind of the place is apart:
 * "вулиця Нафтовиків" and "провулок Нафтовиків" are two places.
 */
final readonly class PlaceName
{
    /** How the kinds are written, in both languages */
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
        'district' => ['район', 'р-н', 'мікрорайон', 'микрорайон', 'мкр', 'масив', 'массив', 'житломасив', 'жилмассив'],
    ];

    /**
     * @param  list<string>  $words  in Latin letters, in alphabetical order
     */
    private function __construct(
        public array $words,
        public ?string $kind,
    ) {}

    public static function of(string $name): self
    {
        // "1-ша" and "1-я" are "1"
        $name = (string) preg_replace('/(\d+)-\p{L}{1,3}\b/u', '$1', mb_strtolower($name));

        $kind = null;
        $rest = [];
        foreach (preg_split("/[^\p{L}\p{N}'’ʼ-]+/u", $name, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $wordKind = self::kind($word);
            if ($wordKind !== null) {
                $kind ??= $wordKind;
            } elseif (preg_match('/^\p{L}$/u', $word) !== 1) {
                // A single letter is an initial: "В.Змієнка"
                $rest[] = $word;
            }
        }

        $words = preg_split('/[^a-z0-9]+/', self::latin(implode(' ', $rest)), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        // People and sites put the first name before or after
        sort($words, SORT_STRING);

        return new self($words, $kind);
    }

    public function normalized(): string
    {
        return implode(' ', $this->words);
    }

    /**
     * Both languages in one alphabet, and close letters become one: "Кузнєцова" and
     * "Кузнецова" are "kuznecova". The rules are of the library, not ours.
     */
    private static function latin(string $text): string
    {
        $latin = Transliterator::create('Any-Latin; Latin-ASCII; Lower()')?->transliterate($text);
        assert(is_string($latin));

        // The soft sign and the apostrophe
        return str_replace("'", '', $latin);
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
