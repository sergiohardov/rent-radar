<?php

use App\Services\Places\PlaceName;

it('writes a name in one way', function (string $name, string $normalized, ?string $kind) {
    expect(PlaceName::of($name))->normalized()->toBe($normalized)->kind->toBe($kind);
})->with([
    ['вулиця Святослава Ріхтера', 'rihtera svatoslava', 'street'],
    ['вул. Ріхтера Святослава', 'rihtera svatoslava', 'street'],
    ['ул.Садовая', 'sadova', 'street'],
    ['бул. Французький', 'francuzkij', 'boulevard'],
    ['пр-т Князя Ярослава Мудрого', 'aroslava knaza mudrogo', 'avenue'],
    ['Фонтанська дор.', 'fontanska', 'road'],
    ['вул. В.Змієнка', 'zmienka', 'street'],
    ['3-й провулок Дунаєвського', '3 dunaevskogo', 'lane'],
    ['1-ша лінія', '1', 'line'],
    ['1-я линия', '1', 'line'],
    ['вулиця Салтикова-Щедріна', 'saltikova sedrina', 'street'],
    ['вул.', '', 'street'],
    ['район Черёмушки', 'ceremuski', 'district'],
    ['р-н Аркадія', 'arkadia', 'district'],
    ['ЖК Сорок третя перлина', '43 perlina', 'complex'],
    ['43-я жемчужина', '43 perlina', null],
]);

it('finds the name of a complex in a text', function (string $name, string $text, bool $isThere) {
    expect(PlaceName::isInText($name, $text))->toBe($isThere);
})->with([
    ['ЖК Родос', 'Гарна квартира поруч ЖК Родос', false],
    ['ЖК Родос', 'Рядом с ЖК «Родос»', false],
    ['ЖК Родос', 'Парк і школа поруч. ЖК Родос, 2 кімнати', true],
    ['ЖК Родос', "Усе поруч\nЖК Родос", true],
    ['ЖК Родос', 'Метро рядом, ЖК Родос', true],
    ['ЖК Еллада', 'Оренда студії в ЖК «Эллада»  перша здача', true],
    ['ЖК Акварель 8', 'спальню в ЖК " Акварель -8" Ак. Вильямса', true],
    ['ЖК Акварель 8', 'в новому будинку ЖК Акварель. Квартира', false],
    ['ЖК Море', 'Квартира з видом на море', false],
    ['ЖК Море', 'Житловий комплекс «Море»', true],
    ['ЖК Море', 'ЖК Мореплавець', false],
    // a number is enough without "ЖК"
    ["ЖК П'ята перлина", 'Сдам в 5 Жемчужине, 5 жемчужина на Архитекторской', true],
    ["ЖК П'ята перлина", '15 Жемчужина', false],
    ['ЖК', 'ЖК', false],
]);

it('does not mind close letters', function (string $one, string $other) {
    expect(PlaceName::of($one)->words)->toBe(PlaceName::of($other)->words);
})->with([
    ['Кузнєцова', 'Кузнецова'],
    ['Пушкінська', 'Пушкинская'],
    ['Канатна', 'Канатная'],
    ['Подъёмная', 'Подъемная'],
    ["В'ячеслава", 'В’ячеслава'],
    ['Ґалаґана', 'Галагана'],
    ['Їжакевича', 'Іжакевича'],
]);

it('writes a text in Latin letters as the library does, only faster', function (string $text, string $latin) {
    // The second time every letter is already known
    expect(PlaceName::latin($text))->toBe($latin)->and(PlaceName::latin($text))->toBe($latin);
})->with([
    'both languages' => ["Здам у Києві, Їжакевича п'ять. Объём, съёмная", 'zdam u kievi, izakevica pat. ob"em, s"emna'],
    'a letter written with a mark over it' => ["и\u{306} та й", 'j ta j'],
    'invisible marks, as after an emoji' => ["реальні\u{FE0F}! 43\u{FE0F} перлина", 'realni! 43 perlina'],
    'nothing to change' => ['LCD City 2', 'lcd city 2'],
]);
