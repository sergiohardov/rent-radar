<?php

use App\Ai\ModelFailed;
use App\Descriptions\ConfirmDraft;
use App\Descriptions\DescribedWish;
use App\Descriptions\Description;
use App\Descriptions\DescriptionReader;
use App\Descriptions\Housing;
use App\Matching\EuroTwoRoomChoice;
use App\Matching\SearchStatus;
use App\Models\City;
use App\Models\Criterion;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use App\Money\Currency;
use App\Questions\Answer;
use App\Sources\SourceName;
use Illuminate\Support\Facades\Exceptions;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Fakes\FakeDescriptionReader;

// The bot has shown how it understood the description: the person confirms it or corrects it

const UNDERSTOOD = 'Двокімнатна в Одесі, бажано посудомийна машина';

function correct(string $text): FakeNutgram
{
    return app(Nutgram::class)->hearMessage([
        'text' => $text,
        'from' => ['id' => 1, 'first_name' => 'Олена'],
        'chat' => ['id' => 1, 'type' => 'private'],
    ])->reply();
}

function pressConfirm(SearchDraft $draft, ?string $version = null): FakeNutgram
{
    return app(Nutgram::class)->hearUpdateType(UpdateType::CALLBACK_QUERY, [
        'from' => ['id' => 1, 'first_name' => 'Олена'],
        'message' => ['message_id' => 77, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private']],
        'data' => "draft:confirm:{$draft->id}:".($version ?? $draft->version()),
    ])->reply();
}

function dishwasher(bool $required): DescribedWish
{
    return new DescribedWish('Є посудомийна машина', null, 'Чи є посудомийна машина?', Answer::Yes, $required);
}

function reads(Description|ModelFailed ...$results): FakeDescriptionReader
{
    app()->instance(DescriptionReader::class, $reader = new FakeDescriptionReader(...$results));

    return $reader;
}

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->odesa = City::factory()->create(['name' => 'Одеса']);
    $this->odesa->feeds()->create(['source' => SourceName::DimRia, 'params' => []]);
    $this->draft = SearchDraft::factory()->create([
        'user_id' => $this->user->id,
        'text' => UNDERSTOOD,
        'city_id' => $this->odesa->id,
        'description' => FakeDescriptionReader::description(roomsMin: 2, roomsMax: 2, wishes: [dishwasher(required: false)]),
    ]);
});

it('corrects by a message and keeps the rest', function () {
    $reader = reads(FakeDescriptionReader::description(roomsMin: 2, roomsMax: 2, wishes: [dishwasher(required: true)]));

    correct('посудомийна обовьязково')
        ->assertReply('sendChatAction', index: 0)
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "<b>Обов'язково:</b>\n• Є посудомийна машина"), 1);

    // the model reads everything again, so the next correction may refer to this one
    expect($reader->texts)->toBe([UNDERSTOOD."\nВиправлення: посудомийна обовьязково"])
        ->and($this->draft->refresh()->text)->toBe($reader->texts[0])
        ->and($this->draft->description->wishes[0]->required)->toBeTrue()
        ->and(Search::count())->toBe(0);
});

it('takes a very short correction', function () {
    $reader = reads(FakeDescriptionReader::description(priceMax: 17000));

    correct('до 17')->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Ціна: до 17 000 грн'), 1);

    expect($reader->texts)->toHaveCount(1);
});

it('adds corrections up beyond the length of one message', function () {
    $this->draft->update(['text' => str_repeat('і', 1000)]);
    reads(FakeDescriptionReader::description());

    correct(str_repeat('ї', 1000));

    expect(mb_strlen($this->draft->refresh()->text))->toBeGreaterThan(2000);
});

it('asks for the city when a correction changes it to an unknown one', function () {
    reads(FakeDescriptionReader::description(cities: ['Київ']));

    correct('ні, в Києві')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'У місті Київ я ще не шукаю.'), 1);

    expect($this->draft->refresh()->city_id)->toBeNull();
});

it('does not lose what was understood when a correction is of no use', function (Description|ModelFailed $result, Closure $answer) {
    Exceptions::fake();
    reads($result);
    $before = $this->draft->getAttributes();

    correct('краще щось інше')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), $answer()), 1);

    expect($this->draft->refresh()->only('text', 'city_id'))->toBe(['text' => $before['text'], 'city_id' => $before['city_id']])
        ->and($this->draft->description->wishes)->toHaveCount(1);
})->with([
    'the model failed' => [new ModelFailed('Overloaded.'), fn () => __('draft.failed_change')],
    'a house' => [fn () => FakeDescriptionReader::description(housing: Housing::House), fn () => __('draft.other_housing')],
    'not a search' => [fn () => FakeDescriptionReader::description(isSearch: false), fn () => '<b>Зрозумів так</b>'],
]);

it('creates the search when the person confirms', function () {
    $known = Criterion::factory()->create(['question' => 'Чи можна жити з котом?']);
    $this->draft->update(['description' => FakeDescriptionReader::description(
        priceMax: 400, currency: Currency::Usd, roomsMin: 1, roomsMax: 2, euroTwoRoom: EuroTwoRoomChoice::Reject,
        floorMin: 2, floorMax: 9, notLastFloor: true, areaMin: 40, areaMax: 60,
        wishes: [
            dishwasher(required: false),
            new DescribedWish('Можна з котом', $known->id, 'Чи можна жити з котом?', Answer::Yes, required: true),
            new DescribedWish('Без комісії', null, 'Чи треба платити комісію?', Answer::No, required: true),
        ],
    )]);

    pressConfirm($this->draft)
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertRaw(fn ($request) => $request->getRaw('message_id') == 77
            && str_starts_with($request->getRaw('text'), '<b>Шукаю для вас квартиру</b>'), 1)
        // the menu offers to see the search now, not to create one
        ->assertReply('sendMessage', ['text' => __('draft.confirmed')], 2)
        ->assertRaw(fn ($request) => $request->getRaw('reply_markup')['keyboard'][0][0]['text'] === 'Мій пошук', 2);

    $search = Search::active()->sole();
    expect($search->text)->toBe(UNDERSTOOD)
        ->and($search->only('user_id', 'city_id', 'status', 'price_max', 'price_currency', 'rooms_min', 'rooms_max', 'euro_two_room',
            'floor_min', 'floor_max', 'not_last_floor', 'area_min', 'area_max'))->toBe([
                'user_id' => $this->user->id, 'city_id' => $this->odesa->id, 'status' => SearchStatus::Active,
                'price_max' => 400, 'price_currency' => Currency::Usd, 'rooms_min' => 1, 'rooms_max' => 2, 'euro_two_room' => EuroTwoRoomChoice::Reject,
                'floor_min' => 2, 'floor_max' => 9, 'not_last_floor' => true, 'area_min' => 40, 'area_max' => 60,
            ])
        ->and($search->wishes->map(fn ($wish) => [$wish->wish, $wish->criterion->question, $wish->expected, $wish->required])->all())->toBe([
                ['Є посудомийна машина', 'Чи є посудомийна машина?', Answer::Yes, false],
                ['Можна з котом', 'Чи можна жити з котом?', Answer::Yes, true],
                ['Без комісії', 'Чи треба платити комісію?', Answer::No, true],
            ])
        // the known question is not added twice
        ->and(Criterion::count())->toBe(3)
        ->and(SearchDraft::count())->toBe(0);
});

it('does not confirm by an old button what the person has not seen there', function () {
    $old = $this->draft->version();
    reads(FakeDescriptionReader::description(priceMax: 17000));
    correct('до 17');

    pressConfirm($this->draft, $old)
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Ціна: до 17 000 грн'), 1);
    expect(Search::count())->toBe(0);

    pressConfirm($this->draft->refresh());
    expect(Search::sole()->price_max)->toBe(17000);
});

it('does not confirm a draft without a city', function () {
    $this->draft->update(['city_id' => null]);

    pressConfirm($this->draft);

    expect(Search::count())->toBe(0)
        ->and(SearchDraft::count())->toBe(1);
});

it('creates one search by two quick presses', function () {
    $confirm = app(ConfirmDraft::class);

    // both have found the draft before either has confirmed it
    [$first, $second] = [SearchDraft::sole(), SearchDraft::sole()];

    expect($confirm->confirm($first))->toBeInstanceOf(Search::class)
        ->and($confirm->confirm($second))->toBeNull()
        ->and(Search::count())->toBe(1);
});

it('does not bring back a draft that was confirmed while the model was reading', function () {
    app()->instance(DescriptionReader::class, new class implements DescriptionReader
    {
        public function read(string $text, ?string $model = null): Description
        {
            app(ConfirmDraft::class)->confirm(SearchDraft::sole());

            return FakeDescriptionReader::description(priceMax: 1);
        }
    });

    correct('до 1 гривні')->assertReply('sendMessage', ['text' => __('draft.late')], 1);

    expect(SearchDraft::count())->toBe(0)
        ->and(Search::sole()->price_max)->toBeNull();
});
