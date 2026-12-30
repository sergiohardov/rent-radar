<?php

use App\Contracts\ExchangeRates;
use App\Enums\Answer;
use App\Enums\Condition;
use App\Enums\Currency;
use App\Enums\PlaceKind;
use App\Enums\SourceName;
use App\Models\Criterion;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\Place;
use App\Models\Search;
use App\Models\SearchCriterion;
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

it('names the site the link leads to and an owner', function (array $listing, string $site) {
    expect(cardText($listing))->toEndWith("\n\n{$site}");
})->with([
    'an owner' => [['source' => SourceName::Olx, 'is_owner' => true], 'OLX · власник'],
    'a realtor' => [['source' => SourceName::Olx, 'is_owner' => false], 'OLX'],
    'ЛУН took it from OLX' => [['source' => SourceName::Lun, 'url' => 'https://www.olx.ua/x-ID1.html'], 'OLX'],
    'ЛУН took it from a site the bot does not read' => [['source' => SourceName::Lun, 'url' => 'https://rieltor.ua/1/'], 'rieltor.ua'],
    'only on ЛУН' => [['source' => SourceName::Lun, 'url' => 'https://lun.ua/uk/realty/1'], 'ЛУН'],
]);

it('says why it is not sure about the district', function (array $listing, string $line) {
    $search = Search::factory()->create();
    $district = Place::factory()->for($search->city)->create(['kind' => PlaceKind::District, 'name' => 'Аркадія']);
    $district->addName('Аркадія');
    $search->places()->create(['place_id' => $district->id, 'kind' => PlaceKind::District, 'mention' => 'в Аркадии', 'wanted' => true]);
    $listing = Listing::factory()->for($search->city)->create(['district' => null, ...$listing]);

    $text = app(ListingCard::class)->text(Decision::factory()->for($listing)->for($search)->create(['unknown' => [Condition::Place]]));

    expect($text)->toContain("\n\n❓ {$line}\n\n");
})->with([
    'in the text' => [['description' => 'Здам квартиру в Аркадії'], 'Район «Аркадія» названо лише в тексті оголошення'],
    'around' => [['nearby_districts' => ['districts' => [['Аркадія']], 'boroughs' => []]], 'Район «Аркадія» названо в сусідніх будинках, а не в цьому'],
    'nowhere' => [[], 'Район: не вдалося підтвердити'],
    // Between the decision and the card the site has named it
    'the site names it now' => [['district' => 'Аркадія'], 'Місце: не вдалося порівняти з пошуком'],
]);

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

/**
 * @param  array<string, array{Answer|null, string|null}>  $wishes  what the listing says about each, null when it was not checked
 */
function cardWithWishes(array $wishes, Answer $expected = Answer::Yes): string
{
    $decision = Decision::factory()->for(Listing::factory()->state(['floor' => null]))->create(['unknown' => [Condition::Floor]]);

    foreach ($wishes as $wish => [$answer, $quote]) {
        $criterion = Criterion::factory()->create();
        SearchCriterion::factory()->for($criterion)->create(['search_id' => $decision->search_id, 'wish' => $wish, 'expected' => $expected]);
        if ($answer !== null) {
            ListingAnswer::factory()->create(['listing_id' => $decision->listing_id, 'criterion_id' => $criterion->id, 'answer' => $answer, 'quote' => $quote]);
        }
    }

    return app(ListingCard::class)->text($decision);
}

it('answers every wish with a quote, before what is unknown', function () {
    $text = cardWithWishes([
        'Можна з котом' => [Answer::Yes, 'Можна з тваринами.'],
        'Паркінг' => [Answer::Conditional, 'за додаткову плату'],
        'Посудомийна машина' => [Answer::Unknown, null],
        'Балкон' => [Answer::No, 'балкону немає'],
        'Вода без світла' => [null, null],
    ]);

    expect($text)->toContain(<<<'TEXT'


        ✅ Можна з котом: «Можна з тваринами»
        ⚠️ Паркінг: «за додаткову плату»
        ❓ Посудомийна машина: не вказано
        ➖ Балкон: «балкону немає»
        ❓ Вода без світла: не вдалося перевірити

        ❓ Поверх: не вказано
        TEXT);
});

it('knows that "no" may be what the person wants', function () {
    expect(cardWithWishes(['Без комісії' => [Answer::No, 'без комиссии']], Answer::No))->toContain('✅ Без комісії: «без комиссии»')
        ->and(cardWithWishes(['Без комісії' => [Answer::Yes, 'комісія 50%']], Answer::No))->toContain('➖ Без комісії: «комісія 50%»');
});

it('keeps a quote on one line and short', function () {
    $text = cardWithWishes(['Можна з котом' => [Answer::Yes, "Можна\nз котом ".str_repeat('дуже ', 30)]]);

    expect($text)->toContain('✅ Можна з котом: «Можна з котом дуже')
        ->and(collect(explode("\n", $text))->first(fn (string $line) => str_starts_with($line, '✅')))->toEndWith('дуже…»');
});

it('drops the last quotes when the card is longer than Telegram allows', function () {
    $wishes = collect(range(1, 15))->mapWithKeys(fn (int $i) => ["Побажання {$i}" => [Answer::Yes, str_repeat('цитата ', 17)]])->all();

    $text = cardWithWishes($wishes);

    expect(mb_strlen(strip_tags($text)))->toBeLessThanOrEqual(1000)
        ->and($text)->toContain('✅ Побажання 1: «цитата', "✅ Побажання 15\n", 'DIM.RIA');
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
