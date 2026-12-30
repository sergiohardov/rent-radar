<?php

use App\Services\Places\DistrictInText;
use App\Services\Places\PlaceName;

// The owner names the district in the text when the site names only a large part of the city

it('finds where the flat is', function (string $name, string $text) {
    expect(DistrictInText::isThere($name, PlaceName::latin($text)))->toBeTrue();
})->with([
    'in it' => ['Аркадія', 'Здам квартиру в Аркадії, поруч море.'],
    'in Russian' => ['Черемушки', 'Сдам квартиру на Черёмушках'],
    'in quotes' => ['Таїрова', 'Здам квартиру на «Таїрова», 5 поверх'],
    'another ending of the word' => ['Молдаванка', 'Затишна квартира на Молдаванці'],
    'two words' => ['Великий Фонтан', 'Квартира на Великому Фонтані'],
    'after adjectives' => ['Центр', 'Квартира в тихому та затишному центрі міста'],
    'the best part of it' => ['Аркадія', 'Квартира в самому серці Аркадії'],
    'after the word district' => ['Черемушки', 'Оренда, район Черемушки, 2 кімнати'],
    'between commas' => ['Аркадія', 'Розташування: Одеса, Аркадія по Генуезькій'],
    'in a line of its own' => ['Чубаївка', "Здам квартиру\nЧубаївка\nБез комісії"],
    'the centre of the city' => ['Центр', "Здам квартиру.\nЦентр міста. Без комісії"],
    'not near, only the same sentence' => ['Аркадія', 'Здам до літа квартиру в Аркадії'],
]);

it('does not take what is around for the place of the flat', function (string $name, string $text) {
    expect(DistrictInText::isThere($name, PlaceName::latin($text)))->toBeFalse();
})->with([
    'near' => ['Аркадія', 'Квартира на Фонтані, поруч Аркадія.'],
    'near, in a list' => ['Аркадія', 'Поруч парк, море, Аркадія.'],
    'near the district' => ['Аркадія', 'Будинок поруч з районом Аркадія'],
    'so many minutes to it' => ['Аркадія', '5 хвилин до Аркадії'],
    'so many minutes, said after it' => ['Центр', "Тихий двір\nЦентр міста у 20 хвилинах їзди"],
    'in the window' => ['Аркадія', 'Панорамний вид на Аркадію'],
    'on the way' => ['Таїрова', 'Зручно їхати в центр міста і на Таїрова'],
    'a beach' => ['Ланжерон', 'До моря недалеко, пляж Ланжерон'],
    'a market' => ['Південний', 'Є ринок Південний, супермаркет'],
    'a street' => ['Аркадія', 'Затишна Аркадійська алея'],
    'a shopping centre' => ['Центр', 'У будинку магазин, торговий центр, школа'],
    'the centre of a district' => ['Центр', 'Квартира в центрі Аркадії'],
    'a side of the world' => ['Південний', 'Тераса на південно-західний бік, вікна на південний схід'],
    'the realtor about themselves' => ['Аркадія', 'Спеціалізуюся на продажу квартир в Аркадії'],
    'another district' => ['Великий Фонтан', 'Квартира на Малому Фонтані'],
    'nothing' => ['Аркадія', ''],
]);
