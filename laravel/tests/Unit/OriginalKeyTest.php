<?php

use App\Services\Sources\OriginalKey;

it('finds the listing a link leads to', function (string $url, ?string $key) {
    expect(OriginalKey::fromUrl($url))->toBe($key);
})->with([
    // the ids are from the site itself
    'OLX' => ['https://www.olx.ua/d/uk/obyavlenie/x-ID11Vwoo.html', 'olx:944852868'],
    'OLX, the other digits out of order' => ['https://www.olx.ua/d/uk/obyavlenie/x-ID10gPwd.html', 'olx:920144059'],
    'DIM.RIA' => ['https://dom.ria.com/uk/realty-dolgosrochnaya-arenda-kvartira-odessa-34998875.html', 'dimria:34998875'],
    'a site the bot does not read' => ['https://rieltor.ua/odessa/flats-rent/view/13343323/', null],
]);
