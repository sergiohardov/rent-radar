<?php

use App\Enums\Currency;
use App\Enums\SourceName;
use App\Models\City;
use App\Models\Listing;
use App\Services\Listings\StoreListing;
use App\Services\Sources\DimRia\DimRiaListingMapper;
use App\Services\Sources\RawListing;
use Illuminate\Support\Facades\DB;

/**
 * @return array<string, mixed>
 */
function savedDimRiaCard(string $id): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/dimria/realty-{$id}.json")), true);
}

it('saves a new listing with everything the site said', function () {
    $city = City::factory()->create();
    $card = savedDimRiaCard('34998875');

    $isNew = app(StoreListing::class)->store((new DimRiaListingMapper)->map($card), $city);

    $listing = Listing::sole();
    expect($isNew)->toBeTrue()
        ->and($listing->city->is($city))->toBeTrue()
        ->and($listing->source)->toBe(SourceName::DimRia)
        ->and($listing->external_id)->toBe('34998875')
        ->and($listing->url)->toEndWith('-34998875.html')
        ->and($listing->title)->toBeNull()
        ->and($listing->description)->toStartWith('Довгострокова оренда без виселення на літо')
        ->and($listing->address)->toBe('вул. Генуезька, 1Ж корпус 1 · Аркадія')
        ->and($listing->street)->toBe('вул. Генуезька')
        ->and($listing->district)->toBe('Аркадія')
        ->and($listing->details)->toBe(['Оперативний показ', 'Гарний краєвид', 'Престижний район'])
        ->and($listing->price)->toBe(1050)
        ->and($listing->currency)->toBe(Currency::Usd)
        ->and([$listing->rooms, $listing->floor, $listing->floors_total])->toBe([2, 19, 26])
        ->and($listing->area)->toBe(67.0)
        ->and($listing->photo_urls)->toHaveCount(5)
        ->and($listing->photo_urls[0])->toEndWith('346341284fl.jpg')
        ->and($listing->raw)->toBe($card);
});

it('keeps the publish time in UTC', function () {
    // 23:55 in Kyiv on 3 October is 20:55 UTC
    app(StoreListing::class)->store((new DimRiaListingMapper)->map(savedDimRiaCard('34999109')), City::factory()->create());

    expect(DB::table('listings')->value('published_at'))->toBe('2026-10-03 20:55:16')
        ->and(Listing::sole()->published_at->toDateTimeString())->toBe('2026-10-03 20:55:16');
});

it('saves a listing once and leaves the saved one as it was', function () {
    $city = City::factory()->create();
    $card = savedDimRiaCard('34998903');
    $store = app(StoreListing::class);

    $first = $store->store((new DimRiaListingMapper)->map($card), $city);
    $again = $store->store((new DimRiaListingMapper)->map(['price' => 9000] + $card), $city);

    expect([$first, $again])->toBe([true, false])
        ->and(Listing::count())->toBe(1)
        ->and(Listing::sole()->price)->toBe(11490);
});

it('keeps unknown fields empty', function () {
    app(StoreListing::class)->store(new RawListing(
        source: SourceName::DimRia,
        externalId: '1',
        url: 'https://dom.ria.com/uk/1.html',
        raw: ['realty_id' => 1],
    ), City::factory()->create());

    $listing = Listing::sole();
    expect($listing->price)->toBeNull()
        ->and($listing->currency)->toBeNull()
        ->and($listing->area)->toBeNull()
        ->and($listing->published_at)->toBeNull()
        ->and($listing->details)->toBe([])
        ->and($listing->photo_urls)->toBe([]);
});
