<?php

use App\Contracts\ExchangeRates;
use App\Enums\Condition;
use App\Enums\Currency;
use App\Enums\EuroTwoRoomChoice;
use App\Models\Listing;
use App\Models\Search;
use App\Services\Matching\EuroTwoRoomDetector;
use App\Services\Matching\FieldFilter;
use App\Services\Matching\FilterResult;
use App\Services\Matching\PlaceFilter;
use App\Services\Places\DistrictParts;
use App\Services\Places\FindPlaces;
use App\Services\Places\Whereabouts;
use Illuminate\Database\Eloquent\Collection;
use Tests\Fakes\FakeExchangeRates;

/**
 * A two-room flat of 50 m² on the 5th floor of 9 for 12 000 hryvnias, with the given fields changed.
 *
 * @param  array<string, mixed>  $conditions
 * @param  array<string, mixed>  $fields
 */
function checkFlat(array $conditions, array $fields = [], ExchangeRates $rates = new FakeExchangeRates): FilterResult
{
    // The places need the directory, so they have their own test
    $search = (new Search($conditions))->setRelation('places', new Collection);

    return (new FieldFilter($rates, new EuroTwoRoomDetector, new PlaceFilter(new FindPlaces, new Whereabouts(new FindPlaces), new DistrictParts)))->check($search, new Listing($fields + [
        'price' => 12000,
        'currency' => Currency::Uah,
        'rooms' => 2,
        'floor' => 5,
        'floors_total' => 9,
        'area' => 50.0,
    ]));
}

it('lets everything through when the search has no conditions', function () {
    $result = checkFlat([], ['price' => null, 'currency' => null, 'rooms' => null, 'floor' => null, 'floors_total' => null, 'area' => null]);

    expect($result->passes())->toBeTrue()
        ->and($result->failed)->toBe([])
        ->and($result->unknown)->toBe([]);
});

it('includes the limits themselves', function (array $conditions, array $fields) {
    $result = checkFlat($conditions, $fields);

    expect($result->passes())->toBeTrue()
        ->and($result->unknown)->toBe([]);
})->with([
    'price' => [['price_max' => 15000], ['price' => 15000]],
    'rooms, from' => [['rooms_min' => 2], ['rooms' => 2]],
    'rooms, to' => [['rooms_max' => 2], ['rooms' => 2]],
    'floor, from' => [['floor_min' => 2], ['floor' => 2]],
    'floor, to' => [['floor_max' => 10], ['floor' => 10, 'floors_total' => 16]],
    'floor before the last' => [['not_last_floor' => true], ['floor' => 8, 'floors_total' => 9]],
    'area, from' => [['area_min' => 40], ['area' => 40.0]],
    'area, to' => [['area_max' => 60], ['area' => 60.0]],
]);

it('rejects what is outside the limits', function (array $conditions, array $fields, Condition $reason) {
    $result = checkFlat($conditions, $fields);

    expect($result->passes())->toBeFalse()
        ->and($result->failed)->toBe([$reason])
        ->and($result->unknown)->toBe([]);
})->with([
    'price above' => [['price_max' => 15000], ['price' => 15001], Condition::Price],
    'too few rooms' => [['rooms_min' => 2], ['rooms' => 1], Condition::Rooms],
    'too many rooms' => [['rooms_max' => 2], ['rooms' => 3], Condition::Rooms],
    'floor below' => [['floor_min' => 2], ['floor' => 1], Condition::Floor],
    'floor above' => [['floor_max' => 10], ['floor' => 11, 'floors_total' => 16], Condition::Floor],
    'last floor' => [['not_last_floor' => true], ['floor' => 9, 'floors_total' => 9], Condition::NotLastFloor],
    'area below' => [['area_min' => 40], ['area' => 39.9], Condition::Area],
    'area above' => [['area_max' => 60], ['area' => 60.1], Condition::Area],
]);

it('passes an unknown value with a mark', function (array $conditions, array $fields, Condition $mark) {
    $result = checkFlat($conditions, $fields);

    expect($result->passes())->toBeTrue()
        ->and($result->unknown)->toBe([$mark]);
})->with([
    'no price' => [['price_max' => 15000], ['price' => null], Condition::Price],
    'no currency' => [['price_max' => 15000], ['currency' => null], Condition::Price],
    'no rooms' => [['rooms_min' => 2], ['rooms' => null], Condition::Rooms],
    'no floor' => [['floor_max' => 10], ['floor' => null], Condition::Floor],
    'no floor to compare with the last' => [['not_last_floor' => true], ['floor' => null], Condition::NotLastFloor],
    'no number of floors' => [['not_last_floor' => true], ['floors_total' => null], Condition::NotLastFloor],
    'no area' => [['area_min' => 40], ['area' => null], Condition::Area],
]);

// One dollar is 45 hryvnias here, one euro is 50
it('compares prices in different currencies', function (int $budget, Currency $budgetCurrency, int $price, Currency $currency, bool $passes) {
    $result = checkFlat(
        ['price_max' => $budget, 'price_currency' => $budgetCurrency],
        ['price' => $price, 'currency' => $currency],
    );

    expect($result->passes())->toBe($passes)
        ->and($result->unknown)->toBe([]);
})->with([
    'dollars within hryvnias' => [18000, Currency::Uah, 400, Currency::Usd, true],
    'dollars above hryvnias' => [17999, Currency::Uah, 400, Currency::Usd, false],
    'euros above hryvnias' => [15000, Currency::Uah, 301, Currency::Eur, false],
    'hryvnias within dollars' => [400, Currency::Usd, 18000, Currency::Uah, true],
    'hryvnias above dollars' => [400, Currency::Usd, 18001, Currency::Uah, false],
    'euros above dollars' => [400, Currency::Usd, 361, Currency::Eur, false],
]);

it('needs no rate when the currencies are the same', function (int $price, bool $passes) {
    $result = checkFlat(
        ['price_max' => 400, 'price_currency' => Currency::Usd],
        ['price' => $price, 'currency' => Currency::Usd],
        new FakeExchangeRates(usd: null),
    );

    expect($result->passes())->toBe($passes)
        ->and($result->unknown)->toBe([]);
})->with(['within' => [400, true], 'above' => [401, false]]);

it('passes a price with a mark when there is no rate to compare it', function () {
    $result = checkFlat(
        ['price_max' => 15000],
        ['price' => 900, 'currency' => Currency::Usd],
        new FakeExchangeRates(usd: null),
    );

    expect($result->passes())->toBeTrue()
        ->and($result->unknown)->toBe([Condition::Price]);
});

it('lets a euro two-room flat listed as one room through with a mark', function (string $text) {
    $result = checkFlat(['rooms_min' => 2, 'rooms_max' => 2], ['rooms' => 1, 'description' => $text]);

    expect($result->passes())->toBeTrue()
        ->and($result->euroTwoRoom)->toBeTrue();
})->with(['named' => 'Здам євродвушку', 'by its layout' => 'Кухня-вітальня та окрема спальня']);

it('marks a euro two-room flat listed as two rooms', function () {
    $result = checkFlat(['rooms_min' => 2], ['description' => 'Здам євродвушку']);

    expect($result->passes())->toBeTrue()
        ->and($result->euroTwoRoom)->toBeTrue();
});

it('still checks everything else about a euro two-room flat', function () {
    $result = checkFlat(['rooms_min' => 2, 'price_max' => 10000], ['rooms' => 1, 'description' => 'Здам євродвушку']);

    expect($result->failed)->toBe([Condition::Price]);
});

it('rejects a euro two-room flat when the person does not want one', function (int $rooms, string $text, array $failed) {
    $result = checkFlat(
        ['rooms_min' => 2, 'rooms_max' => 2, 'euro_two_room' => EuroTwoRoomChoice::Reject],
        ['rooms' => $rooms, 'description' => $text],
    );

    expect($result->failed)->toBe($failed);
})->with([
    'listed as one room, named' => [1, 'Здам євродвушку', [Condition::Rooms, Condition::EuroTwoRoom]],
    'listed as one room, by its layout' => [1, 'Кухня-вітальня та окрема спальня', [Condition::Rooms]],
    'listed as two rooms, named' => [2, 'Здам євродвушку', [Condition::EuroTwoRoom]],
    // the layout may be read wrong: the flat is shown with a mark, not lost
    'listed as two rooms, by its layout' => [2, 'Кухня-вітальня та окрема спальня', []],
    'a plain two-room flat' => [2, 'Дві кімнати', []],
]);

it('says nothing about a euro two-room flat to those who do not look for two rooms', function (array $conditions, int $rooms, bool $passes) {
    $result = checkFlat($conditions, ['rooms' => $rooms, 'description' => 'Кухня-вітальня та окрема спальня']);

    expect($result->passes())->toBe($passes)
        ->and($result->euroTwoRoom)->toBeFalse();
})->with([
    'one room' => [['rooms_max' => 1], 1, true],
    'three rooms' => [['rooms_min' => 3], 1, false],
    'any rooms' => [[], 1, true],
    'three rooms listed' => [['rooms_min' => 2], 3, true],
]);

it('gives every reason at once, and what is unknown too', function () {
    $result = checkFlat(
        ['price_max' => 10000, 'rooms_min' => 3, 'floor_max' => 4, 'area_min' => 40],
        ['area' => null],
    );

    expect($result->passes())->toBeFalse()
        ->and($result->failed)->toBe([Condition::Price, Condition::Rooms, Condition::Floor])
        ->and($result->unknown)->toBe([Condition::Area]);
});

it('honours an explicit euro two-room exclusion for any or one room', function (array $range) {
    $result = checkFlat($range + ['euro_two_room' => EuroTwoRoomChoice::Reject], ['rooms' => 1, 'description' => 'Здам євродвушку']);
    expect($result->failed)->toContain(Condition::EuroTwoRoom);
})->with([[[]], [['rooms_min' => 1, 'rooms_max' => 1]]]);
