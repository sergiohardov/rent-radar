<?php

namespace App\Services\Places;

use Normalizer;
use Transliterator;

/**
 * The name of a street, a district or a complex in a simple form, so that "вул. Ріхтера Святослава" and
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
        'station' => ['метро', 'станція', 'станция'],
        'complex' => ['жк', 'жр', 'комплекс', 'житловий', 'жилой', 'апарт-комплекс'],
    ];

    /** One name in two languages, and the letters do not tell it: every eighth complex of Odesa is one */
    private const TRANSLATIONS = ['жемчужина' => 'перлина'];

    /**
     * @param  list<string>  $words  in Latin letters, in alphabetical order
     */
    private function __construct(
        public array $words,
        public ?string $kind,
    ) {}

    public static function of(string $name): self
    {
        $kind = null;
        $rest = [];
        foreach (self::split($name) as $word) {
            $wordKind = self::kind($word);
            if ($wordKind !== null) {
                $kind ??= $wordKind;
            } elseif (preg_match('/^\p{L}$/u', $word) !== 1) {
                // A single letter is an initial: "В.Змієнка"
                $rest[] = $word;
            }
        }

        $words = self::simple($rest);
        // People and sites put the first name before or after
        sort($words, SORT_STRING);

        return new self($words, $kind);
    }

    public function normalized(): string
    {
        return implode(' ', $this->words);
    }

    /**
     * How a Russian name would be in Ukrainian: "Дерибасовская" is "Дерибасівська", "Крыжановка" is
     * "Крижанівка". For many places the map has only the Ukrainian one.
     *
     * @return self|null null when there is nothing to change
     */
    public function inUkrainian(): ?self
    {
        // "ы" is the only letter that has become "y"
        $words = array_map(fn (string $word) => (string) preg_replace(['/y/', '/(?<=[a-z])[oe]v(?=sk|k[a-z]{1,2}$)/'], ['i', 'iv'], $word), $this->words);
        if ($words === $this->words) {
            return null;
        }
        sort($words, SORT_STRING);

        return new self($words, $this->kind);
    }

    /**
     * Whether a text says this name after "ЖК". Without it "море" is only the sea. A name with
     * a number is enough by itself: "43 жемчужина".
     */
    public static function isInText(string $name, string $text, bool $includeNearby = false): bool
    {
        // A nearby complex is a landmark, not necessarily the building itself. Only the name right after the
        // word: "Школа поруч. ЖК Родос" is about the building
        if (! $includeNearby) {
            $text = (string) preg_replace('/\b(?:поруч(?: з| із| зі)?|біля|поблизу|рядом(?: с| со)?|возле|около)[\h"«“„\']+(?:ЖК[\h"«“„\']+)?[\p{L}\p{N}-]+/iu', ' ', $text);
        }
        $words = array_filter(self::split($name), fn (string $word) => self::kind($word) === null);
        $name = implode(' ', self::simple(array_values($words)));
        if ($name === '') {
            return false;
        }

        $mark = preg_match('/\d/', $name) === 1 ? '' : '(zk|z k|kompleks[a-z]*) ';

        return preg_match("/\b{$mark}{$name}\b/", implode(' ', self::simple(self::split($text)))) === 1;
    }

    /**
     * @return list<string>
     */
    private static function split(string $text): array
    {
        // "1-ша" and "1-я" are "1"
        $text = (string) preg_replace('/(\d+)-\p{L}{1,3}\b/u', '$1', mb_strtolower($text));

        return preg_split("/[^\p{L}\p{N}'’ʼ-]+/u", $text, flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @param  list<string>  $words
     * @return list<string> in the same order
     */
    private static function simple(array $words): array
    {
        $words = array_map(fn (string $word) => self::TRANSLATIONS[$word] ?? $word, NumberWords::toDigits($words));

        return preg_split('/[^a-z0-9]+/', self::latin(implode(' ', $words)), flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Both languages in one alphabet, and close letters become one: "Кузнєцова" and
     * "Кузнецова" are "kuznecova". The rules are of the library, not ours.
     */
    public static function latin(string $text): string
    {
        // Making it takes longer than the work itself, and a search reads thousands of texts. A letter becomes
        // the same whatever is around it, so each is asked for once: it is ten times faster than whole texts
        static $transliterator = null;
        static $letters = [];
        $transliterator ??= Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
        assert($transliterator instanceof Transliterator);

        // "й" may be written as "и" and a mark over it
        $text = (string) Normalizer::normalize($text);
        $latin = strtr($text, $letters);
        preg_match_all('/[^\x00-\x7F]/u', $latin, $left);
        $new = array_diff(array_unique($left[0]), array_keys($letters));
        if ($new !== []) {
            foreach ($new as $letter) {
                // A mark without its letter, as after an emoji, is nothing
                $letters[$letter] = (string) preg_replace('/\p{Mn}/u', '', (string) $transliterator->transliterate($letter));
            }
            $latin = strtr($text, $letters);
        }
        $latin = strtolower($latin);

        // The soft sign and the apostrophe. "Пушкинская" is "Пушкінська": the map has the old names of a street
        // in Ukrainian only, and people write them in Russian
        return (string) preg_replace('/aa\b/', 'a', str_replace("'", '', $latin));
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
