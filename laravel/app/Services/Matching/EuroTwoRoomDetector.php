<?php

namespace App\Services\Matching;

use App\Enums\EuroTwoRoomSign;

/**
 * Finds a euro two-room flat, a kitchen-living room plus one bedroom, in a
 * listing's text. Sites often list it as one room.
 */
final class EuroTwoRoomDetector
{
    /**
     * "Euro" in Russian or Ukrainian: not "not a euro…", and not a part of "евроремонт", "евроокна" and the like.
     */
    private const EURO = '(?<!не\s)[еєe]вро(?![\s\-–—]*(ремонт|окн|вікн|двер|пе|стандарт|бетон|вагонк|ламінат|ламинат|сантехн|техн|мебл|меб))';

    private const NAMED = [
        // евродвушка, євродвошка, евро-двушка, евро двухкомнатная, євро двокімнатна, евро 2-к, евро 2х
        '/'.self::EURO.'[\s\-–—]*(двуш|двош|двух|двок|дво-|2[\s\-–—]*(х|к|кк|ком|кім)(?![а-яіїєґ\w]*\s*(этаж|поверх)))/iu',
        // 2-к евро, двушка-евро, двухкомнатная (евро)
        '/(\b2[\s\-–—]*(х|к|кк)\b|двуш\w*|двош\w*|двухкомнатн\w*|двокімнатн\w*)[\s\-–—(«"\']*'.self::EURO.'/iu',
    ];

    /** A kitchen-living room or kitchen-studio */
    private const KITCHEN_LIVING = '/кухн[яиюіе]?[\s\-–—]*(гостин|вітальн|студи|студі|студио)/iu';

    /**
     * The noun only: "двуспальная кровать" and "спальне місце" are a bed, not a bedroom.
     */
    private const BEDROOM = '(?<![а-яіїєґ])спальн(я|и|ю|ей|ею|і|ям|ях|ями|е)(?![а-яіїєґ])(?![\s\-–—]*(місц|мест))';

    /**
     * "Дві окремі спальні", "2 спальни", "с двумя спальнями": two real rooms besides the kitchen.
     * Plural only: "поверх 2, спальня" is one.
     */
    private const TWO_BEDROOMS = '/(?<![а-яіїєґ\d])(дві|две|двома|двумя|двух|двох|2|обидві|обе)[\s\-–—]*(х\s+)?([а-яіїєґ\'’]+(і|ї|ые|ие|ими|ыми|их|ых)\s+){0,2}(спальн(і|и|ями|ях)|спален|спалень)(?![а-яіїєґ])(?![\s\-–—]*(місц|мест))/iu';

    public function detect(?string ...$texts): ?EuroTwoRoomSign
    {
        $text = implode("\n", array_filter($texts));

        foreach (self::NAMED as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return EuroTwoRoomSign::Named;
            }
        }

        return preg_match(self::KITCHEN_LIVING, $text) === 1
            && preg_match('/'.self::BEDROOM.'/iu', $text) === 1
            && preg_match(self::TWO_BEDROOMS, $text) === 0
                ? EuroTwoRoomSign::Layout
                : null;
    }
}
