<?php

use App\Enums\Currency;
use App\Enums\SourceName;
use App\Services\Sources\Lun\LunSource;
use App\Services\Sources\RawListing;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * @return list<RawListing>
 */
function readLun(): array
{
    $listings = [];
    foreach (app(LunSource::class)->fetch(['geo_id' => 10016589]) as $found) {
        $listings[] = $found->read();
    }

    return $listings;
}

beforeEach(fn () => fakeLun());

it('asks for long-term rent of flats in the city, newest first, page by page', function () {
    readLun();

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://flatfy.ua/api/realties?')
        && $request['geo_id'] === 10016589 && $request['section_id'] === 2 && $request['sort'] === 'insert_time' && $request['page'] === 1);
    // the second one is empty, so there is no third
    Http::assertSentCount(2);
});

it('reads the fields of a listing taken from another site', function () {
    [$listing] = readLun();

    expect($listing->source)->toBe(SourceName::Lun)
        ->and($listing->externalId)->toBe('4731869313')
        ->and($listing->url)->toBe('https://rieltor.ua/odessa/flats-rent/view/10000001/')
        ->and([$listing->price, $listing->currency])->toBe([600, Currency::Usd])
        ->and([$listing->rooms, $listing->floor, $listing->floorsTotal, $listing->area])->toBe([2, 3, 22, 68.5])
        ->and([$listing->street, $listing->complex])->toBe(['Французький бульвар', "ЖК Дев'ятнадцята перлина"])
        // the small district, not Приморський
        ->and($listing->district)->toBe('Аркадія')
        ->and($listing->address)->toBe("Французький бульвар, 1 · ЖК Дев'ятнадцята перлина · Аркадія")
        ->and($listing->publishedAt->utc()->toDateTimeString())->toBe('2026-12-25 17:44:11')
        ->and($listing->photoUrls[0])->toBe('https://market-images.lunstatic.net/lun-ua/1280/960/images/offers/dd9e5ea051b9f062ae69333c763cb492.jpg')
        ->and($listing->isOwner)->toBeFalse()
        ->and($listing->originalKey)->toBeNull();
});

it('keeps the marks of the site and leaves out what it does not say', function () {
    expect(array_column(readLun(), 'details'))->toBe([
        ['Працює без світла: вода, опалення, ліфт, інтернет'],
        ['Від власника', 'Можна з деякими тваринами', 'Працює без світла: інтернет'],
        ['Від власника', 'Можна з деякими тваринами', 'Працює без світла: вода, опалення, ліфт, інтернет'],
    ]);
});

it('knows a copy of a listing from OLX', function () {
    // the link ends with ID11Vwoo
    expect(array_column(readLun(), 'originalKey'))->toBe([null, 'olx:944852868', null]);
});
