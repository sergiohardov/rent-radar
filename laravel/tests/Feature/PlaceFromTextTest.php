<?php

use App\Contracts\CardSender;
use App\Enums\Condition;
use App\Enums\PlaceKind;
use App\Exceptions\ModelFailed;
use App\Jobs\MatchListing;
use App\Jobs\ReadListingPlaces;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\ModelCall;
use App\Models\Place;
use App\Models\Search;
use App\Models\Settings;
use App\Telegram\ListingCard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeCardSender;

// OLX names only a large district: the street and the complex are read from the text by a model

/**
 * The model will write these places out.
 *
 * @param  array{string, string, string, string}  ...$places  the quote, the name, the kind, the relation
 */
function modelReadsPlaces(array ...$places): void
{
    Settings::current()->fill(['openai_key' => 'panel-key'])->save();
    $json = json_encode(['places' => array_map(fn (array $place) => array_combine(['quote', 'name', 'kind', 'relation'], $place), $places)]);

    Http::fake(['api.openai.com/*' => Http::response([
        'id' => 'resp_1', 'status' => 'completed', 'model' => 'gpt-6-luna',
        'output' => [['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $json, 'annotations' => []]]]],
        'usage' => ['input_tokens' => 700, 'output_tokens' => 60],
    ])]);
}

beforeEach(function () {
    app()->instance(CardSender::class, new FakeCardSender);
    $this->search = Search::factory()->create(['rooms_min' => 2]);
    $this->place = fn (string $name, PlaceKind $kind = PlaceKind::Street) => tap(
        Place::factory()->for($this->search->city)->create(['name' => $name, 'kind' => $kind]),
        fn (Place $place) => $place->addName($name),
    );
    $this->wants = fn (Place $place, bool $wanted = true) => $this->search->places()->create([
        'place_id' => $place->id, 'kind' => $place->kind, 'mention' => $place->name, 'wanted' => $wanted,
    ]);
    $this->kanatna = ($this->place)('Канатная улица');
    ($this->place)('Базарная улица');
    // A listing as OLX gives it: no street, no complex
    $this->comes = function (string $text, array $fields = []): ?Decision {
        $listing = Listing::factory()->for($this->search->city)->create(['address' => 'Приморський район', 'district' => null, 'description' => $text, ...$fields]);
        MatchListing::dispatchSync($listing);

        return Decision::first();
    };
});

it('takes a flat on the street the text names', function () {
    ($this->wants)($this->kanatna);
    modelReadsPlaces(['на Канатной', 'Канатная', 'street', 'in']);

    $decision = ($this->comes)('Сдам квартиру на Канатной');

    expect($decision->unknown->all())->toBe([])
        ->and($decision->listing->text_places)->toBe([['kind' => 'street', 'name' => 'Канатная']])
        ->and(ModelCall::sole()->listing_id)->toBe($decision->listing_id)
        ->and(app(ListingCard::class)->text($decision))->toContain('📍 Канатная · Приморський район');
});

it('leaves out a flat on another street', function () {
    ($this->wants)($this->kanatna);
    modelReadsPlaces(['на Базарной', 'Базарная', 'street', 'in']);

    expect(($this->comes)('Сдам на Базарной'))->toBeNull();
});

it('knows that a house at a corner is on both streets', function (bool $wanted, array $unknown) {
    ($this->wants)($this->kanatna, $wanted);
    modelReadsPlaces(['Канатной', 'Канатная', 'street', 'in'], ['Базарной', 'Базарная', 'street', 'in']);

    expect(($this->comes)('угол Базарной и Канатной')?->unknown->all())->toBe($unknown);
})->with([
    'wanted' => [true, []],
    // it may stand on the other one
    'not wanted' => [false, [Condition::Place]],
]);

it('does not take the word of the model alone', function (string $text, array $place) {
    ($this->wants)($this->kanatna);
    modelReadsPlaces($place);

    $decision = ($this->comes)($text);

    expect($decision->unknown->all())->toBe([Condition::Place])
        ->and($decision->listing->text_places)->toBe([]);
})->with([
    'there are no such words' => ['Сдам квартиру', ['на Базарной', 'Базарная', 'street', 'in']],
    'the name is not the quoted one' => ['Сдам на Канатной', ['на Канатной', 'Базарная', 'street', 'in']],
    'another number' => ['Сдам в 53 жемчужине', ['53 жемчужине', '54 жемчужина', 'complex', 'in']],
    'only near, the model says' => ['Рядом с Базарной', ['Базарной', 'Базарная', 'street', 'near']],
    'only near, the text says' => ['5 минут до Базарной', ['Базарной', 'Базарная', 'street', 'in']],
]);

it('reads a complex and tells it from another', function (string $text, array $place, ?array $unknown) {
    ($this->wants)(($this->place)('ЖК Акрополь', PlaceKind::Complex));
    ($this->place)('ЖК Кадорр Сити', PlaceKind::Complex);
    ($this->place)('ЖК Кадорр Парк', PlaceKind::Complex);
    modelReadsPlaces($place);

    expect(($this->comes)($text)?->unknown->all())->toBe($unknown);
})->with([
    'the same' => ['Сдам в Акрополе', ['в Акрополе', 'Акрополь', 'complex', 'in'], []],
    'another' => ['Сдам в Кадорр Сити', ['в Кадорр Сити', 'Кадорр Сити', 'complex', 'in'], null],
    'the directory does not know it' => ['Сдам в Сезаме', ['в Сезаме', 'Сезам', 'complex', 'in'], [Condition::Place]],
]);

it('cannot tell by a part of several names', function () {
    ($this->wants)(($this->place)('ЖК Кадорр Сити', PlaceKind::Complex));
    ($this->place)('ЖК Кадорр Парк', PlaceKind::Complex);
    modelReadsPlaces(['в Кадорр', 'Кадорр', 'complex', 'in']);

    expect(($this->comes)('Сдам в Кадорр')?->unknown->all())->toBe([Condition::Place]);
});

it('believes the site more than the text', function () {
    ($this->wants)(($this->place)('Аркадия', PlaceKind::District));
    ($this->place)('Таирова', PlaceKind::District);
    Place::whereIn('name', ['Приморський'])->update(['is_borough' => true]);
    ($this->place)('Приморський', PlaceKind::District)->update(['is_borough' => true]);
    modelReadsPlaces(['на Таирова', 'Таирова', 'district', 'in']);

    // the site: only the borough, so the text decides
    expect(($this->comes)('Сдам на Таирова', ['district' => 'Приморський']))->toBeNull()
        // the site: exactly there
        ->and(($this->comes)('Сдам на Таирова', ['district' => 'Аркадия'])?->unknown->all())->toBe([]);
    Http::assertSentCount(1);
});

it('does not ask when there is nothing to learn', function (array $listing, bool $hasPlace = true) {
    if ($hasPlace) {
        ($this->wants)($this->kanatna);
    }
    Http::fake();

    ($this->comes)('Сдам квартиру', $listing);

    Http::assertNothingSent();
})->with([
    'the fields do not suit' => [['rooms' => 1]],
    'the site names the street' => [['street' => 'Базарная улица']],
    'no text' => [['description' => null]],
    'the search has no place' => [[], false],
]);

it('sends the card with a mark when the model does not work', function () {
    ($this->wants)($this->kanatna);
    $listing = Listing::factory()->for($this->search->city)->create(['description' => 'Сдам на Канатной']);

    (new ReadListingPlaces($listing))->failed(new ModelFailed('busy'));

    expect(Decision::sole()->unknown->all())->toBe([Condition::Place])
        ->and($listing->refresh()->text_places)->toBe([]);
});

it('goes on for every search when another job has read the text first', function () {
    Queue::fake();
    $listing = Listing::factory()->for($this->search->city)->create(['description' => 'Сдам квартиру', 'text_places' => []]);

    app()->call([new ReadListingPlaces($listing, [$this->search->user_id]), 'handle']);

    Queue::assertPushed(MatchListing::class, fn (MatchListing $job) => $job->listing->is($listing) && $job->searchId === null);
});

it('does not ask over the daily limit', function () {
    Mail::fake();
    Settings::current()->fill(['daily_limit_cents' => 0])->save();
    ($this->wants)($this->kanatna);
    Http::fake();

    expect(($this->comes)('Сдам на Канатной')->unknown->all())->toBe([Condition::Place]);
    Http::assertNothingSent();
});

it('reads the text again when it has changed while the model was reading it', function () {
    ($this->wants)($this->kanatna);
    modelReadsPlaces(['Канатній', 'Канатна', 'street', 'in']);
    $listing = Listing::factory()->for($this->search->city)->create(['address' => 'Приморський район', 'district' => null, 'description' => 'Здам на Канатній']);
    Queue::fake();
    $job = new ReadListingPlaces($listing);
    // The bot reads the card again at the same time
    Listing::whereKey($listing->id)->update(['description' => 'Здам на Базарній']);

    app()->call([$job, 'handle']);

    expect($listing->fresh()->text_places)->toBeNull();
    Queue::assertPushed(MatchListing::class, 1);
});
