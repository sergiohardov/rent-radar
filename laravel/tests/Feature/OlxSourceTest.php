<?php

use App\Enums\Currency;
use App\Enums\SourceName;
use App\Services\Sources\Olx\OlxSource;
use App\Services\Sources\RawListing;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * @return list<RawListing|null>
 */
function readOlx(): array
{
    $listings = [];
    foreach (app(OlxSource::class)->fetch(['region_id' => 9, 'city_id' => 62]) as $found) {
        $listings[] = $found->read();
    }

    return $listings;
}

/**
 * The saved page with changes.
 *
 * @param  array<string, mixed>  $changes  by the path in the answer
 */
function olxPage(array $changes): array
{
    $page = json_decode(file_get_contents(__DIR__.'/../Fixtures/olx/offers-odesa.json'), true);
    foreach ($changes as $path => $value) {
        data_set($page, $path, $value);
    }

    return $page;
}

it('asks for long-term rent of flats in the city, newest first', function () {
    fakeOlx();

    readOlx();

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://www.olx.ua/api/v1/offers/?')
        && $request['category_id'] === 1760 && $request['region_id'] === 9 && $request['city_id'] === 62
        && $request['sort_by'] === 'created_at:desc' && $request['offset'] === 0 && $request['limit'] === 50
        // with 1.1 the site refuses
        && $request->toPsrRequest()->getProtocolVersion() === '2.0');
    Http::assertSentCount(1);
});

it('reads the next page while the site names one', function () {
    Http::fakeSequence()->push(olxPage(['links.next' => ['href' => 'x']]))->push(olxPage(['data' => []]));

    readOlx();

    Http::assertSent(fn (Request $request) => $request['offset'] === 50);
    Http::assertSentCount(2);
});

it('leaves out the paid listings: they are old', function () {
    fakeOlx();

    expect(array_column(readOlx(), 'externalId'))->toBe(['944852868', '944852869']);
});

it('reads the fields of a listing', function () {
    fakeOlx();

    [$listing] = readOlx();

    expect($listing->source)->toBe(SourceName::Olx)
        ->and($listing->url)->toBe('https://www.olx.ua/d/uk/obyavlenie/sdam-kvartiru-ot-hozyaina-ID11Vwoo.html')
        ->and($listing->title)->toBe('Сдам квартиру от хозяина')
        // a web page as a text
        ->and($listing->description)->toBe("Сдам уютную квартиру.\n\nУлица Канатная & Базарная.")
        ->and([$listing->price, $listing->currency])->toBe([550, Currency::Usd])
        ->and([$listing->rooms, $listing->floor, $listing->floorsTotal, $listing->area])->toBe([1, 14, 25, 42.9])
        // the site knows only the large district
        ->and([$listing->address, $listing->district, $listing->street, $listing->complex])->toBe(['Приморський район', 'Приморський', null, null])
        ->and($listing->publishedAt->utc()->toDateTimeString())->toBe('2026-12-26 14:03:19')
        ->and($listing->photoUrls[0])->toBe('https://ireland.apollo.olxcdn.com:443/v1/files/yf6h1qpm6i892-UA/image;s=1280x960');
});

it('keeps the form of the site as marks, but not what is not ticked', function () {
    fakeOlx();

    [$first, $second] = readOlx();

    expect($first->details)->toContain('Без комісії', 'Домашні улюбленці: Так, маленький песик(до 10 кг) 🐕', 'Опалення: Власна котельня')
        ->and(implode("\n", $first->details))->not->toContain('Поверх:', 'Ціна', 'Для спільної оренди')
        // not ticked there
        ->and(implode("\n", $second->details))->not->toContain('комісії');
});

it('skips a listing that is no longer active', function () {
    Http::fake(['*' => Http::response(olxPage(['data.1.status' => 'disabled']))]);

    expect(readOlx())->toHaveCount(2)->{0}->toBeNull();
});
