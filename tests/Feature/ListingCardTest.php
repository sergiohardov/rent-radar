<?php

use App\Matching\Condition;
use App\Models\Decision;
use App\Models\Listing;
use App\Money\Currency;
use App\Money\ExchangeRates;
use App\Telegram\ListingCard;
use Tests\Fakes\FakeExchangeRates;

/**
 * @param  array<string, mixed>  $listing
 * @param  array<string, mixed>  $decision
 */
function cardText(array $listing = [], array $decision = []): string
{
    return app(ListingCard::class)->text(
        Decision::factory()->for(Listing::factory()->state($listing))->create($decision),
    );
}

beforeEach(function () {
    app()->instance(ExchangeRates::class, new FakeExchangeRates(usd: 45.24));
});

it('says what decides at a glance', function () {
    expect(cardText())->toBe(<<<'TEXT'
        💵 <b>12 000 грн</b>
        🏠 2 кімнати · 50 м² · 5 поверх з 9
        📍 вул. Генуезька, 1 · Аркадія

        DIM.RIA
        TEXT);
});

it('adds hryvnias to a price in another currency', function () {
    expect(cardText(['price' => 350, 'currency' => Currency::Usd]))->toContain('💵 <b>350 $</b> (≈ 15 800 грн)');
});

it('shows only the original price without a rate', function () {
    app()->instance(ExchangeRates::class, new FakeExchangeRates(usd: null));

    expect(cardText(['price' => 350, 'currency' => Currency::Usd]))->toContain("💵 <b>350 $</b>\n");
});

it('counts rooms in Ukrainian', function (int $rooms, string $text) {
    expect(cardText(['rooms' => $rooms]))->toContain("🏠 {$text} ·");
})->with([[1, '1 кімната'], [2, '2 кімнати'], [5, '5 кімнат']]);

it('names a euro two-room flat instead of its rooms', function () {
    expect(cardText(['rooms' => 1, 'area' => 47.5], ['euro_two_room' => true]))->toContain('🏠 Євродвушка · 47.5 м² ·');
});

it('leaves out what the site does not say', function () {
    $text = cardText(['price' => null, 'currency' => null, 'rooms' => null, 'area' => null, 'floors_total' => null, 'address' => null]);

    expect($text)->toBe(<<<'TEXT'
        💵 <b>Ціна не вказана</b>
        🏠 5 поверх

        DIM.RIA
        TEXT);
});

it('lists what the person asked about and the listing does not say', function () {
    $text = cardText(
        ['floor' => null, 'area' => null],
        ['unknown' => [Condition::Floor, Condition::Area]],
    );

    expect($text)->toContain("\n\n❓ Поверх: не вказано\n❓ Площа: не вказано\n\n");
});

it('tells a missing price from one it could not compare', function () {
    $unknown = ['unknown' => [Condition::Price]];

    expect(cardText(['price' => null], $unknown))->not->toContain('❓')
        ->and(cardText(['currency' => Currency::Usd], $unknown))->toContain('❓ Ціна: не вдалося порівняти з бюджетом');
});

it('has a text for every condition that may be unknown', function (Condition $condition) {
    expect(__("card.unknown.{$condition->value}"))->not->toStartWith('card.');
})->with([Condition::Price, Condition::Rooms, Condition::Floor, Condition::NotLastFloor, Condition::Area]);

it('warns about the term with a quote, after what is unknown', function () {
    $text = cardText(
        ['area' => null, 'description' => 'Є генератор. Ціна до травня- 13000, влітку- 16000'],
        ['unknown' => [Condition::Area]],
    );

    expect($text)->toEndWith(<<<'TEXT'
        ❓ Площа: не вказано

        ⚠️ Зверніть увагу на строк: «Ціна до травня- 13000, влітку- 16000»

        DIM.RIA
        TEXT);
});

it('does not warn when the flat is let without a limit', function () {
    expect(cardText(['description' => 'Довгострокова оренда без виселення на літо']))->not->toContain('⚠️');
});

it('does not let the text of a site break the markup', function () {
    expect(cardText(['address' => 'ЖК <Море> & Сонце', 'description' => 'Здам <b> до літа']))
        ->toContain('📍 ЖК &lt;Море&gt; &amp; Сонце')
        ->toContain('«Здам &lt;b&gt; до літа»');
});
