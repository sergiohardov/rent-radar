<?php

use App\Matching\Condition;
use App\Matching\FieldFilter;
use App\Matching\FilterResult;
use App\Models\Listing;
use App\Models\Search;
use App\Money\Currency;

/**
 * A two-room flat of 50 m² on the 5th floor of 9 for 12 000 hryvnias, with the given fields changed.
 *
 * @param  array<string, mixed>  $conditions
 * @param  array<string, mixed>  $fields
 */
function checkFlat(array $conditions, array $fields = []): FilterResult
{
    return (new FieldFilter)->check(new Search($conditions), new Listing($fields + [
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
    'price in dollars, not converted yet' => [['price_max' => 15000], ['price' => 900, 'currency' => Currency::Usd], Condition::Price],
    'no rooms' => [['rooms_min' => 2], ['rooms' => null], Condition::Rooms],
    'no floor' => [['floor_max' => 10], ['floor' => null], Condition::Floor],
    'no floor to compare with the last' => [['not_last_floor' => true], ['floor' => null], Condition::NotLastFloor],
    'no number of floors' => [['not_last_floor' => true], ['floors_total' => null], Condition::NotLastFloor],
    'no area' => [['area_min' => 40], ['area' => null], Condition::Area],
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
