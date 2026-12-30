<?php

use App\Contracts\CardSender;
use App\Enums\Condition;
use App\Enums\DistrictDoubt;
use App\Enums\PlaceKind;
use App\Jobs\MatchListing;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\Place;
use App\Models\Search;
use App\Services\Matching\FieldFilter;
use App\Services\Places\PlaceName;
use Tests\Fakes\FakeCardSender;

// A search with streets, districts and complexes gets only the flats there

beforeEach(function () {
    app()->instance(CardSender::class, new FakeCardSender);
    $this->search = Search::factory()->create();
    // The directory of the city, a place by all its names
    $place = function (array $fields, string ...$names): Place {
        $place = Place::factory()->for($this->search->city)->create(['name' => $names[0], ...$fields]);
        foreach ($names as $one) {
            $place->names()->create(['name' => $one, 'normalized' => PlaceName::of($one)->normalized()]);
        }

        return $place;
    };
    $this->street = fn (string ...$names) => $place([], ...$names);
    $this->district = fn (string ...$names) => $place(['kind' => PlaceKind::District], ...$names);
    $this->borough = fn (string ...$names) => $place(['kind' => PlaceKind::District, 'is_borough' => true], ...$names);
    $this->sakharova = ($this->street)('вулиця Академіка Сахарова', 'вулиця Горького');
    ($this->street)('Канатна вулиця');
    $this->complex = fn (string $name, ?string $street) => $place(['kind' => PlaceKind::Complex, 'street' => $street], $name);
    // What the person has named
    $this->wants = fn (?Place $place, bool $wanted = true, PlaceKind $kind = PlaceKind::Street) => $this->search->places()->create([
        'place_id' => $place?->id, 'kind' => $kind, 'mention' => 'як написала людина', 'wanted' => $wanted,
    ]);
    // A new listing with these fields
    $this->listed = function (array $fields): ?Decision {
        MatchListing::dispatchSync(Listing::factory()->for($this->search->city)->create($fields));

        return Decision::first();
    };
    // A new listing with this street and district
    $this->comes = fn (?string $street, ?string $district = null) => ($this->listed)(['street' => $street, 'district' => $district]);
});

it('takes a flat on the street, however the site writes it', function (string $street) {
    ($this->wants)($this->sakharova);

    expect(($this->comes)($street)?->unknown->all())->toBe([]);
})->with(['вул. Академіка Сахарова', 'Академика Сахарова улица', 'вул. Сахарова', 'вул. Горького', 'вул. Нова(Горького)']);

it('leaves out a flat on another street', function () {
    ($this->wants)($this->sakharova);

    expect(($this->comes)('вул. Канатна'))->toBeNull();
});

it('takes any of the streets', function () {
    ($this->wants)($this->sakharova);
    ($this->wants)(($this->street)('Садова вулиця'));

    expect(($this->comes)('вул. Садова'))->not->toBeNull();
});

it('still looks where it did when an admin hides the place', function () {
    ($this->wants)($this->sakharova);
    $this->sakharova->hide();

    expect(($this->comes)('вул. Канатна'))->toBeNull()
        ->and(($this->comes)('вул. Сахарова')?->unknown->all())->toBe([]);
});

it('does not lose a flat when it cannot tell the street', function (?string $street) {
    ($this->wants)($this->sakharova);

    expect(($this->comes)($street)?->unknown->all())->toBe([Condition::Place]);
})->with([
    'the site does not say' => [null],
    'not in the directory' => ['вул. Сезамова'],
    // it may be a mistake or another street
    'only alike' => ['вул. Канатова'],
]);

it('takes both of two streets with one name', function () {
    ($this->wants)(($this->street)('Сонячна вулиця'));
    ($this->street)('Сонячна вулиця');

    expect(($this->comes)('вул. Сонячна')?->unknown->all())->toBe([]);
});

it('looks in the whole city when it does not know the place', function (Closure $wants) {
    $wants->call($this);

    expect(($this->comes)('вул. Канатна')?->unknown->all())->toBe([]);
})->with([
    'no places' => [fn () => null],
    'a street the person goes on without' => [fn () => ($this->wants)(null)],
    'an unknown street the person does not want' => [fn () => ($this->wants)(null, wanted: false)],
]);

it('takes a flat in the district, whatever the street is', function (string $district) {
    ($this->wants)(($this->district)('Слобідка', 'Слободка'), kind: PlaceKind::District);

    expect(($this->comes)('вул. Канатна', $district)?->unknown->all())->toBe([]);
})->with(['Слобідка', 'Слободка', 'район Слобідка']);

it('leaves out a flat in another district', function () {
    ($this->wants)(($this->district)('Аркадія'), kind: PlaceKind::District);
    ($this->district)('Таїрова');

    expect(($this->comes)('вул. Канатна', 'Таїрова'))->toBeNull();
});

it('does not lose a flat when it cannot tell the district', function (?string $district) {
    ($this->wants)(($this->district)('Аркадія'), kind: PlaceKind::District);
    ($this->borough)('Приморський');

    expect(($this->comes)('вул. Канатна', $district)?->unknown->all())->toBe([Condition::Place]);
})->with([
    'the site does not say' => [null],
    'not in the directory' => ['Сезам'],
    // Аркадія is in it, and so are many others
    'only the borough' => ['Приморський'],
]);

it('notices when the owner names the district, but never decides by it', function (?string $district, string $text, ?bool $isNamed) {
    ($this->wants)(($this->district)('Аркадія'), kind: PlaceKind::District);
    ($this->district)('Таїрова');
    $listing = Listing::factory()->for($this->search->city)->create(['district' => $district, 'title' => null, 'description' => $text]);

    $result = app(FieldFilter::class)->check($this->search->load('places.place.names', 'places.place.city'), $listing);

    // null: the site has named the district itself, and its word is enough
    expect($result->districtDoubt)->toBe(match ($isNamed) {
        true => DistrictDoubt::InText,
        false => DistrictDoubt::Unconfirmed,
        null => null,
    })
        ->and(in_array(Condition::Place, $result->unknown, true))->toBe($isNamed !== null);
})->with([
    'named' => [null, 'Здам квартиру в Аркадії', true],
    'only near' => [null, 'Поруч Аркадія', false],
    'another one' => [null, 'Здам квартиру на Таїрова', false],
    'the site says yes' => ['Аркадія', 'Здам квартиру в Аркадії', null],
    'the site says no' => ['Таїрова', 'Здам квартиру в Аркадії', null],
]);

it('does not look in the text for a district the person does not want', function () {
    ($this->wants)(($this->district)('Аркадія'), wanted: false, kind: PlaceKind::District);
    $listing = Listing::factory()->for($this->search->city)->create(['district' => null, 'description' => 'Здам квартиру в Аркадії']);

    expect(app(FieldFilter::class)->check($this->search->load('places.place.names', 'places.place.city'), $listing)->districtDoubt)->toBeNull();
});

describe('the houses around', function () {
    beforeEach(function () {
        ($this->wants)(($this->district)('Аркадія'), kind: PlaceKind::District);
        ($this->district)('Таїрова');
        ($this->borough)('Приморський');
        ($this->borough)('Київський');
        // What the site calls the district of the flat, of the houses around and what the owner writes
        $this->check = fn (?string $district, ?array $around, string $text = '') => app(FieldFilter::class)->check(
            $this->search->load('places.place.names', 'places.place.city'),
            Listing::factory()->for($this->search->city)->create([
                'district' => $district, 'title' => null, 'description' => $text,
                'nearby_districts' => $around === null ? null : ['districts' => $around, 'boroughs' => []],
            ]),
        );
        $this->others = [['Таїрова'], ['Таїрова'], ['Таїрова']];
    });

    it('tell whether the flat may be in the district', function (?string $district, ?array $around, string $text, ?DistrictDoubt $doubt, bool $passes) {
        $result = ($this->check)($district, $around, $text);

        expect($result->passes())->toBe($passes)
            ->and($result->districtDoubt)->toBe($doubt)
            ->and($result->unknown)->toBe($doubt === null ? [] : [Condition::Place]);
    })->with([
        // The word of the site is enough
        'the site names it' => ['Аркадія', [['Таїрова'], ['Таїрова'], ['Таїрова']], '', null, true],
        'only the borough, a house around is there' => ['Приморський', [['Таїрова'], ['Аркадія'], ['Таїрова']], '', DistrictDoubt::Nearby, true],
        'one owner of a house names it, another does not' => ['Приморський', [['Аркадія', 'Таїрова'], ['Таїрова'], ['Таїрова']], '', DistrictDoubt::Nearby, true],
        // One house is often named by two districts
        'another one, a house around is there' => ['Таїрова', [['Аркадія']], '', DistrictDoubt::Nearby, true],
        'only the borough, no house around is there' => ['Приморський', [['Таїрова'], ['Таїрова'], ['Таїрова']], '', null, false],
        'nothing, no house around is there' => [null, [['Таїрова'], ['Таїрова'], ['Таїрова']], '', null, false],
        'only the borough, too few houses' => ['Приморський', [['Таїрова'], ['Таїрова']], '', DistrictDoubt::Unconfirmed, true],
        'another one, too few houses' => ['Таїрова', [], '', null, false],
        'no point' => ['Приморський', null, '', DistrictDoubt::Unconfirmed, true],
        'the owner saves it' => ['Приморський', [['Таїрова'], ['Таїрова'], ['Таїрова']], 'Здам квартиру в Аркадії', DistrictDoubt::InText, true],
        'the owner says more than the houses' => ['Приморський', [['Аркадія'], ['Таїрова'], ['Таїрова']], 'Здам квартиру в Аркадії', DistrictDoubt::InText, true],
    ]);

    it('tell a borough by the boroughs', function () {
        $this->search->places()->delete();
        ($this->wants)($this->search->city->places()->where('name', 'Приморський')->sole(), kind: PlaceKind::District);
        $answer = fn (string $district, array $boroughs) => app(FieldFilter::class)->check(
            $this->search->load('places.place.names', 'places.place.city'),
            Listing::factory()->for($this->search->city)->create(['district' => $district, 'nearby_districts' => ['districts' => [['Аркадія']], 'boroughs' => $boroughs]]),
        );

        expect($answer('Таїрова', [['Київський'], ['Київський'], ['Київський']])->passes())->toBeFalse()
            ->and($answer('Аркадія', [['Приморський'], ['Приморський'], ['Приморський']])->districtDoubt)->toBe(DistrictDoubt::Nearby);
    });

    it('do not make a flat doubtful when the site says it is not where the person does not want', function (?string $district, array $around, array $unknown) {
        $this->search->places()->update(['wanted' => false]);

        $result = ($this->check)($district, $around);

        expect($result->passes())->toBeTrue()->and($result->unknown)->toBe($unknown)->and($result->districtDoubt)->toBeNull();
    })->with([
        'the site names another' => ['Таїрова', [['Аркадія'], ['Аркадія'], ['Аркадія']], []],
        'only the borough, a house around is there' => ['Приморський', [['Аркадія'], ['Таїрова'], ['Таїрова']], [Condition::Place]],
        'only the borough, no house around is there' => ['Приморський', [['Таїрова'], ['Таїрова'], ['Таїрова']], []],
    ]);
});

it('tells one borough from another, but not what is inside', function () {
    ($this->wants)(($this->borough)('Приморський'), kind: PlaceKind::District);
    ($this->borough)('Київський');
    ($this->district)('Аркадія');

    expect(($this->comes)('вул. Канатна', 'Київський'))->toBeNull()
        ->and(($this->comes)('вул. Канатна', 'Аркадія')?->unknown->all())->toBe([Condition::Place]);
});

it('looks for a complex by its name, then in the text, then by the street', function (array $listing, ?array $unknown) {
    ($this->wants)(($this->complex)('ЖК Сорок третя перлина', 'вул. Академіка Сахарова'), kind: PlaceKind::Complex);
    ($this->complex)('ЖК Родос', 'вул. Академіка Сахарова');

    expect(($this->listed)($listing)?->unknown->all())->toBe($unknown);
})->with([
    'the site names it' => [['complex' => 'ЖК Сорок третя перлина', 'street' => 'вул. Канатна'], []],
    // the name is stronger than the text
    'the site names another' => [['complex' => 'ЖК Родос', 'street' => 'вул. Сахарова', 'description' => 'Поруч ЖК 43 жемчужина'], null],
    'the site names an unknown one' => [['complex' => 'ЖК Сезам', 'street' => 'вул. Канатна'], [Condition::Place]],
    'only the text names it' => [['street' => 'вул. Канатна', 'description' => 'Сдам в ЖК «43 Жемчужина»'], []],
    'on its street' => [['street' => 'вул. Сахарова'], [Condition::Place]],
    'on another street' => [['street' => 'вул. Канатна'], null],
    'no street' => [['street' => null], [Condition::Place]],
    'an unknown street' => [['street' => 'вул. Сезамова'], [Condition::Place]],
]);

it('does not reject by the street when that of the complex is unknown', function (?string $street) {
    ($this->wants)(($this->complex)('ЖК Родос', $street), kind: PlaceKind::Complex);

    expect(($this->listed)(['street' => 'вул. Канатна'])?->unknown->all())->toBe([Condition::Place]);
})->with([null, 'вул. Сезамова']);

it('takes a flat on the street or in the district when the person has named both', function (?string $street, ?string $district, ?array $unknown) {
    ($this->wants)($this->sakharova);
    ($this->wants)(($this->district)('Аркадія'), kind: PlaceKind::District);
    ($this->district)('Таїрова');

    expect(($this->comes)($street, $district)?->unknown->all())->toBe($unknown);
})->with([
    'on the street' => ['вул. Сахарова', 'Таїрова', []],
    'in the district' => ['вул. Канатна', 'Аркадія', []],
    'in none' => ['вул. Канатна', 'Таїрова', null],
    'maybe in the district' => ['вул. Канатна', null, [Condition::Place]],
]);

it('leaves out a flat where the person does not want to live', function (?string $street, ?string $district, ?array $unknown) {
    ($this->wants)(($this->district)('Аркадія'), kind: PlaceKind::District);
    ($this->wants)($this->sakharova, wanted: false);
    ($this->district)('Таїрова');

    expect(($this->comes)($street, $district)?->unknown->all())->toBe($unknown);
})->with([
    'in the district, on another street' => ['вул. Канатна', 'Аркадія', []],
    'in the district, but on that street' => ['вул. Сахарова', 'Аркадія', null],
    'in the district, the street is unknown' => [null, 'Аркадія', [Condition::Place]],
    'in another district' => ['вул. Канатна', 'Таїрова', null],
]);

it('takes the rest of the city when the person says only where not to live', function () {
    ($this->wants)($this->sakharova, wanted: false);

    expect(($this->comes)('вул. Сахарова'))->toBeNull()
        ->and(($this->comes)('вул. Канатна')?->unknown->all())->toBe([]);
});

it('flags a nearby complex as unconfirmed for a wanted place', function () {
    ($this->wants)(($this->complex)('ЖК Родос', 'вул. Академіка Сахарова'), kind: PlaceKind::Complex);
    expect(($this->listed)(['street' => 'вул. Канатна', 'description' => 'Поруч ЖК Родос'])?->unknown->all())->toBe([Condition::Place]);
});

it('leaves out an unwanted complex only by the word of the site', function (array $listing, ?array $unknown) {
    ($this->wants)(($this->complex)('ЖК Родос', 'вул. Академіка Сахарова'), wanted: false, kind: PlaceKind::Complex);
    ($this->complex)('ЖК Альтаїр', 'вул. Академіка Сахарова');

    expect(($this->listed)($listing)?->unknown->all())->toBe($unknown);
})->with([
    'the site names it' => [['complex' => 'ЖК Родос', 'street' => 'вул. Сахарова'], null],
    'the site names another' => [['complex' => 'ЖК Альтаїр', 'street' => 'вул. Сахарова'], []],
    // it may be the one next door
    'only the text names it' => [['street' => 'вул. Канатна', 'description' => 'Поруч ЖК Родос'], [Condition::Place]],
    'on another street' => [['street' => 'вул. Канатна'], []],
]);

it('looks on the street the person has chosen for an unknown district', function () {
    // "район Сахарова"
    ($this->wants)($this->sakharova, kind: PlaceKind::District);

    expect(($this->comes)('вул. Канатна', 'Таїрова'))->toBeNull()
        ->and(($this->comes)('вул. Сахарова', 'Таїрова'))->not->toBeNull();
});

it('shows the street in the preview of a search', function () {
    ($this->wants)($this->sakharova);
    ($this->wants)(($this->district)('Таїрова'), wanted: false, kind: PlaceKind::District);
    Listing::factory()->for($this->search->city)->create(['street' => 'вул. Канатна']);

    $this->artisan("searches:preview {$this->search->id}")
        ->expectsOutputToContain('in: вулиця Академіка Сахарова, not in: Таїрова')
        ->expectsOutputToContain('Rejected: 1 of 1')
        ->expectsOutputToContain('place');
});

describe('a district with others inside', function () {
    beforeEach(function () {
        $this->search->city->update(['name' => 'Київ']);
        $this->pechersk = ($this->district)('Печерськ');
        foreach (['Чорна Гора', 'Звіринець', 'Саперне Поле', 'Оболонь'] as $name) {
            ($this->district)($name);
        }
        ($this->borough)('Печерський');
        $this->unknown = fn (?string $district, array $around = [], string $text = ''): ?array => ($this->listed)([
            'district' => $district, 'title' => null, 'description' => $text, 'nearby_districts' => ['districts' => $around, 'boroughs' => []],
        ])?->unknown->all();
        $this->others = [['Саперне Поле'], ['Оболонь'], ['Оболонь']];
    });

    it('takes their flats too', function (?string $district, array $around, string $text, ?array $unknown) {
        ($this->wants)($this->pechersk, kind: PlaceKind::District);

        expect(($this->unknown)($district, $around, $text))->toBe($unknown);
    })->with([
        'itself' => ['Печерськ', [], '', []],
        'one inside' => ['Чорна Гора', [], '', []],
        // Only next to it
        'one that is not inside' => ['Саперне Поле', [['Оболонь'], ['Оболонь'], ['Оболонь']], '', null],
        'a house around is in one inside' => ['Печерський', [['Оболонь'], ['Звіринець'], ['Оболонь']], '', [Condition::Place]],
        'the owner names one inside' => ['Печерський', [['Оболонь'], ['Оболонь'], ['Оболонь']], 'Здам квартиру на Чорній Горі', [Condition::Place]],
        'none' => ['Печерський', [['Оболонь'], ['Оболонь'], ['Оболонь']], '', null],
    ]);

    it('leaves out the one the person does not want', function () {
        ($this->wants)($this->pechersk, kind: PlaceKind::District);
        ($this->wants)(Place::where('name', 'Чорна Гора')->sole(), wanted: false, kind: PlaceKind::District);

        expect(($this->unknown)('Чорна Гора'))->toBeNull()->and(($this->unknown)('Звіринець'))->toBe([]);
    });

    it('is left out with them', function () {
        ($this->wants)($this->pechersk, wanted: false, kind: PlaceKind::District);

        expect(($this->unknown)('Чорна Гора'))->toBeNull()->and(($this->unknown)('Оболонь'))->toBe([]);
    });

    it('is not taken when only the one inside is wanted', function () {
        ($this->wants)(Place::where('name', 'Чорна Гора')->sole(), kind: PlaceKind::District);

        expect(($this->unknown)('Печерськ', $this->others))->toBeNull()->and(($this->unknown)('Чорна Гора'))->toBe([]);
    });
});
