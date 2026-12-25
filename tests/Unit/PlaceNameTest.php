<?php

use App\Places\PlaceName;

it('writes a name in one way', function (string $name, string $normalized, ?string $kind) {
    expect(PlaceName::of($name))->normalized()->toBe($normalized)->kind->toBe($kind);
})->with([
    ['вулиця Святослава Ріхтера', 'rihtera svatoslava', 'street'],
    ['вул. Ріхтера Святослава', 'rihtera svatoslava', 'street'],
    ['ул.Садовая', 'sadovaa', 'street'],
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
]);

it('does not mind close letters', function (string $one, string $other) {
    expect(PlaceName::of($one)->words)->toBe(PlaceName::of($other)->words);
})->with([
    ['Кузнєцова', 'Кузнецова'],
    ['Подъёмная', 'Подъемная'],
    ["В'ячеслава", 'В’ячеслава'],
    ['Ґалаґана', 'Галагана'],
    ['Їжакевича', 'Іжакевича'],
]);
