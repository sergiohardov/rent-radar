<?php

use App\Enums\Currency;
use App\Enums\SourceName;
use App\Services\Sources\DimRia\DimRiaListingMapper;

/**
 * @return array<string, mixed>
 */
function dimriaCard(string $id): array
{
    return json_decode(file_get_contents(__DIR__."/../Fixtures/dimria/realty-{$id}.json"), true);
}

it('maps a card in dollars with a street, house and district', function () {
    $card = dimriaCard('34998875');

    $listing = (new DimRiaListingMapper)->map($card);

    expect($listing->source)->toBe(SourceName::DimRia)
        ->and($listing->externalId)->toBe('34998875')
        ->and($listing->url)->toBe('https://dom.ria.com/uk/realty-dolgosrochnaya-arenda-kvartira-odessa-arkadiya-genuezskaya-ulitsa-34998875.html')
        ->and($listing->raw)->toBe($card)
        ->and($listing->title)->toBeNull()
        ->and($listing->description)->toStartWith('Довгострокова оренда без виселення на літо')
        ->and($listing->address)->toBe('вул. Генуезька, 999Т · Аркадія')
        ->and($listing->complex)->toBe('ЖК Еллада')
        ->and($listing->price)->toBe(1050)
        ->and($listing->currency)->toBe(Currency::Usd)
        ->and([$listing->rooms, $listing->floor, $listing->floorsTotal])->toBe([2, 19, 26])
        ->and($listing->area)->toBe(67.0);
});

it('keeps the street and district when the house number is empty', function () {
    $listing = (new DimRiaListingMapper)->map(dimriaCard('34998903'));

    expect($listing->address)->toBe('вул. Академіка Корольова · Таїрова')
        ->and($listing->price)->toBe(11490)
        ->and($listing->currency)->toBe(Currency::Uah);
});

it('reads the publish time as Kyiv time without an offset', function () {
    $listing = (new DimRiaListingMapper)->map(dimriaCard('34999109'));

    // 23:55 in Kyiv on 3 October is summer time, UTC+3
    expect($listing->publishedAt->utc()->toDateTimeString())->toBe('2026-10-03 20:55:16');
});

it('leaves the publish time unknown when it comes in another format', function () {
    $card = dimriaCard('34999109');
    $card['publishing_date'] = 'вчора';

    expect((new DimRiaListingMapper)->map($card)->publishedAt)->toBeNull();
});

it('puts the main photo first and keeps every photo', function () {
    $card = dimriaCard('34999109');
    $card['main_photo'] = 'dom/photo/1/3.jpg';
    $card['photos'] = [
        '1' => ['file' => 'dom/photo/1/1.jpg', 'ordering' => 2],
        '2' => ['file' => 'dom/photo/1/2.jpg', 'ordering' => 1],
        '3' => ['file' => 'dom/photo/1/3.jpg', 'ordering' => 3],
        '4' => ['file' => 'dom/photo/1/4.jpg', 'ordering' => 4],
        '5' => ['file' => 'dom/photo/1/5.jpg', 'ordering' => 5],
        '6' => ['file' => 'dom/photo/1/6.jpg', 'ordering' => 6],
        '7' => ['file' => 'dom/photo/1/7.jpg', 'ordering' => 7],
    ];

    $listing = (new DimRiaListingMapper)->map($card);

    expect($listing->photoUrls)->toBe([
        'https://cdn.riastatic.com/photos/dom/photo/1/3fl.jpg',
        'https://cdn.riastatic.com/photos/dom/photo/1/2fl.jpg',
        'https://cdn.riastatic.com/photos/dom/photo/1/1fl.jpg',
        'https://cdn.riastatic.com/photos/dom/photo/1/4fl.jpg',
        'https://cdn.riastatic.com/photos/dom/photo/1/5fl.jpg',
        'https://cdn.riastatic.com/photos/dom/photo/1/6fl.jpg',
        'https://cdn.riastatic.com/photos/dom/photo/1/7fl.jpg',
    ]);
});

it('puts the marks of the site into words', function (array $marks, array $details) {
    $card = $marks + dimriaCard('35272766-unfinished');

    expect((new DimRiaListingMapper)->map($card)->details)->toBe($details);
})->with([
    'animals allowed' => [['withAnimal' => true], ['Можна з тваринами']],
    'no animals' => [['withoutAnimal' => true, 'secondaryUtp' => ['Тихий двір', 'Укриття в будинку']], ['Без тварин', 'Тихий двір', 'Укриття в будинку']],
    'none' => [[], []],
    'of another shape' => [['withAnimal' => 'maybe', 'secondaryUtp' => [' ', ['id' => 1], null]], []],
    'no list at all' => [['secondaryUtp' => 'Тихий двір'], []],
]);

it('takes the Russian description when there is no Ukrainian one', function () {
    $card = dimriaCard('34999109');
    $card['description_uk'] = ' ';

    $listing = (new DimRiaListingMapper)->map($card);

    expect($listing->description)->toStartWith('Сдам 1-комнатную квартиру');
});

it('takes the point of the house', function () {
    $listing = (new DimRiaListingMapper)->map(['latitude' => 46.4825, 'longitude' => 30.7233] + dimriaCard('34999109'));

    expect([$listing->latitude, $listing->longitude])->toBe([46.4825, 30.7233]);
});

it('leaves the point unknown when the site has none', function (array $point) {
    $listing = (new DimRiaListingMapper)->map($point + dimriaCard('34999109'));

    expect([$listing->latitude, $listing->longitude])->toBe([null, null]);
})->with([
    'no fields' => [[]],
    'zeros of an unfinished listing' => [['latitude' => 0, 'longitude' => 0]],
    'only a half' => [['latitude' => 46.4825, 'longitude' => 0]],
    'not numbers' => [['latitude' => '', 'longitude' => ['30.7233']]],
]);

it('leaves unknown what the card does not say', function () {
    $card = dimriaCard('34999109');
    $card['currency_type'] = 'zł';
    unset(
        $card['rooms_count'], $card['floor'], $card['total_square_meters'], $card['publishing_date'],
        $card['street_name_uk'], $card['district_name_uk'], $card['main_photo'], $card['photos'],
    );

    $listing = (new DimRiaListingMapper)->map($card);

    expect($listing->currency)->toBeNull()
        ->and($listing->price)->toBe(5000)
        ->and($listing->rooms)->toBeNull()
        ->and($listing->floor)->toBeNull()
        ->and($listing->area)->toBeNull()
        ->and($listing->publishedAt)->toBeNull()
        ->and($listing->address)->toBeNull()
        ->and($listing->photoUrls)->toBe([]);
});

it('links by the id when the card has no address of its page', function () {
    $card = dimriaCard('34999109');
    unset($card['beautiful_url']);

    expect((new DimRiaListingMapper)->map($card)->url)->toBe('https://dom.ria.com/uk/realty-34999109.html');
});
