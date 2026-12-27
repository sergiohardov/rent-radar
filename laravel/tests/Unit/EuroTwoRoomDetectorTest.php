<?php

use App\Enums\EuroTwoRoomSign;
use App\Services\Matching\EuroTwoRoomDetector;

it('finds a euro two-room flat named in the text, however it is spelled', function (string $text) {
    expect((new EuroTwoRoomDetector)->detect($text))->toBe(EuroTwoRoomSign::Named);
})->with([
    'Сдам евродвушку на Палия',
    'Здам євродвушку довгостроково',
    'Довгострокова оренда євродвушки в ЖК «Элегия Парк»',
    '1-кімнатна квартира (євродвошка) площею 43 м²',
    'Евро-двушка в ЖК Море',
    'евро двушка, 6 жемчужина',
    'ЄВРО ДВУШКА',
    'Евродвухкомнатная квартира',
    'евро-двухкомнатная',
    'Здам євро двокімнатну квартиру',
    'Сдается евро 2-к квартира',
    'евро 2х на Каманина',
    'Сдам 2к евро возле моря',
    'двушка-евро в новом доме',
]);

it('finds one by its layout: a kitchen-living room and a bedroom', function (string $text) {
    expect((new EuroTwoRoomDetector)->detect($text))->toBe(EuroTwoRoomSign::Layout);
})->with([
    'Кухня-студия и спальня в новом доме',
    'Простора кухня-студія та окрема спальня',
    'кухня гостиная, спальня с двуспальной кроватью',
    'Отдельная спальня, кухня-гостиная и зона для отдыха',
    'кухня-вітальня, спальня, гардероб',
    'Кухня-гостиная, в спальне шкаф-купе',
    'кухня-студія, у спальні кондиціонер',
    'Поверх 2 спальня окрема, кухня-вітальня 20 м²',
    'Окремо кухня-вітальня на два спальних місця, спальня з шафою',
]);

it('does not take two bedrooms and a kitchen-living room for it', function (string $text) {
    expect((new EuroTwoRoomDetector)->detect($text))->toBeNull();
})->with([
    'Дві окремі спальні, простора кухня-вітальня, гардеробна',
    'Дві окремі спальні Простора кухня-вітальня з обідньою зоною',
    'Оренда 3 кімнатна квартира (2 спальні + кухня студія) 125 кв.м.',
    'Оренда просторової квартири з двома спальнями, кухня-вітальня',
    'Две большие светлые спальни и кухня-гостиная',
    'Кухня-студия, 2-х спальная квартира с двумя спальнями',
]);

it('does not take other "euro" words or a plain one-room flat for it', function (string $text) {
    expect((new EuroTwoRoomDetector)->detect($text))->toBeNull();
})->with([
    'Однокомнатная квартира с евроремонтом, 2 этаж',
    'Евро ремонт, двухкомнатная техника — нет',
    'евроокна, двушка рядом не сдаётся',
    'ЖК Новая Европа, однокімнатна квартира студійного типу',
    'Квартира-студия с кухней-студией',
    'Кухня-гостиная 20 м², санузел совмещён',
    'Сдам 1 комнатную, цена 400 евро, 2 этаж',
    'евро 2 этаж',
    'Кухня-студия, двуспальная кровать, санузел',
    'Кухня-гостиная и спальное место у окна',
    'кухня-студія, спальне місце на дивані',
    'кухня-студія, спальні місця на дивані',
    'Полноценная двухкомнатная, не евродвушка',
    'Повноцінна, НЕ ЄВРОДВУШКА',
]);

it('reads the title and the description together', function () {
    expect((new EuroTwoRoomDetector)->detect('Кухня-студия 18 м²', null, 'Окрема спальня з балконом'))
        ->toBe(EuroTwoRoomSign::Layout);
});

it('finds nothing in an empty text', function () {
    expect((new EuroTwoRoomDetector)->detect(null, null))->toBeNull();
});
