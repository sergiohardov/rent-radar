<?php

namespace App\Services\Places;

/**
 * Whether the text of a listing says that the flat is in a district. The site often names only a large
 * part of the city, and the owner writes "в Аркадії", "на Таїрова" or "Одеса, Черемушки". The name alone
 * is not enough: "поруч Аркадія", "вид на Аркадію" and "пляж Аркадія" are not about the house.
 *
 * The words are in Latin letters, as PlaceName makes them: one rule for both languages.
 */
final class DistrictInText
{
    /** So much of the text around the name is looked at */
    private const AROUND = 90;

    /** "в тихому та затишному центрі", "на Нових Черемушках" */
    private const ADJECTIVES = '(?:[a-z]+(?:omu|om|oj|ij|ih)\s+(?:(?:ta|i|j)\s+)?){0,3}';

    /** "в самому серці Аркадії", "на початку Молдаванки" */
    private const PART_OF = '(?:serci|serdce|centri|centre|pocatku|nacale)';

    private const DISTRICT = '(?:(?:mikro)?rajon[a-z]*|(?:mk)?r-n[a-z]*|mkr|z?masiv[a-z]*|massiv[a-z]*)';

    /** What is in the window: "вид на Аркадію", "вікна виходять на Південний" */
    private const VIEW = '(?:vid[a-z]*|vikn[a-z]*|okn[a-z]*|vihod[a-z]*|vihid|dorog[a-z]*)';

    /** How to get there: "зручно їхати в центр і на Таїрова" */
    private const ROAD = '/\b(?:[a-z]*ihat[a-z]*|[a-z]*ehat[a-z]*|dobrat[a-z]*|distat[a-z]*|dobirat[a-z]*|transport[a-z]*|marsrut[a-z]*)\b/';

    /** A side of the world, not the district "Південний": "на південний схід" */
    private const SIDE = '/^[\s-]*(?:shid|zahid|vostok|zapad|storon)/';

    /** A list after one of these is about what is around: "Поруч парк, море, Аркадія" */
    private const NEAR = '/\b(?:poruc[a-z]*|bila|poblizu|nepodalik|nedalek[a-z]*|blizk[a-z]*|radom|vozle|okolo|dostupn[a-z]*|dosazn[a-z]*|hv|hvilin[a-z]*|minut[a-z]*|metr[a-z]*|krok[a-z]*|sag[a-z]*)\b/';

    /** The realtor about themselves: "спеціалізуюся на продажу квартир в Аркадії" */
    private const ABOUT_REALTOR = '/\b(?:special[a-z]*|zajmaus[a-z]*|zanimaus[a-z]*|prodaz[a-z]*)\b/';

    /**
     * @param  string  $name  one of the names of the district
     * @param  string  $text  in Latin letters, see PlaceName::latin()
     */
    public static function isThere(string $name, string $text): bool
    {
        $name = trim(PlaceName::latin($name));
        preg_match_all('/\b'.self::inAnyCase($name).'\b/', $text, $found, PREG_OFFSET_CAPTURE);

        foreach ($found[0] as [$said, $at]) {
            $before = substr($text, max(0, $at - self::AROUND), min($at, self::AROUND));
            $after = substr($text, $at + strlen($said), self::AROUND);

            if (self::isAboutFlat($said, $before, $after, isMainForm: $said === $name)) {
                return true;
            }
        }

        return false;
    }

    private static function isAboutFlat(string $said, string $before, string $after, bool $isMainForm): bool
    {
        $sentence = (string) preg_replace('/^.*[.!?;\n]/s', '', $before);
        $isPartOfAnother = preg_match('/^'.self::PART_OF.'$/', $said) === 1
            // "в центрі Аркадії", but not "в центрі міста" or "в центрі на Буніна"
            && preg_match('/^\s+(?!mist|gorod|odes|[a-z]{1,3}\b)[a-z]/', $after) === 1;
        if ($isPartOfAnother || preg_match(self::SIDE, $after) === 1 || preg_match(self::ABOUT_REALTOR, $sentence) === 1) {
            return false;
        }

        $quote = '["<(]*$/';
        // "район Черемушки", "у районі Аркадії", but not "поруч з районом Аркадія"
        if (preg_match('/([a-z]*)\s*\b'.self::DISTRICT.'[\s.:-]*'.$quote, $before, $match) === 1) {
            return preg_match('/^(?:z|iz|do|vid|ot|bila|poruc|radom|vozle|okolo)$/', $match[1]) !== 1;
        }
        // "в Аркадії". "На південний схід", "їхати в центр" are directions: the case is another
        if (preg_match('/([a-z]*)\s*\b(?:v|u|na)\s+'.self::ADJECTIVES.'(?:'.self::PART_OF.'\s+)?'.$quote, $before, $match) === 1) {
            return (! $isMainForm || preg_match('/(?:ova|ovo|ogo)$/', $said) === 1)
                && preg_match('/^'.self::VIEW.'$/', $match[1]) !== 1
                && preg_match(self::ROAD, $sentence) !== 1;
        }

        // Between commas or alone in a line: "Одеса, Аркадія по Генуезька 3", "Центр міста"
        return $isMainForm
            && preg_match('/(?:^|[\n.,:;!?\/|(-]|\bodess?a)\s*'.$quote, $before) === 1
            && preg_match('/^[">)]*\s*(?:$|[\n.,:;!?\/|)-]|(?:po|vul|zk|mista|goroda)\b)/', $after) === 1
            // "Центр міста у 20 хвилинах"
            && preg_match(self::NEAR, $sentence.' '.preg_replace('/[.,;!?\n].*$/s', '', $after)) !== 1;
    }

    /**
     * Both languages change the ends of the words: "Молдаванка", "на Молдаванці", "Великий Фонтан",
     * "на Великому Фонтані".
     */
    private static function inAnyCase(string $name): string
    {
        $words = preg_split('/[^a-z0-9]+/', $name, flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return implode('[\s-]+', array_map(function (string $word) {
            $stem = (string) preg_replace('/[aeiouyj]+$/', '', $word);

            return (string) preg_replace('/k$/', '[kc]', $stem).'[a-z]{0,3}';
        }, $words));
    }
}
