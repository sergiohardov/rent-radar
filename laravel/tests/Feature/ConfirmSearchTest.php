<?php

use App\Contracts\DescriptionReader;
use App\Enums\Answer;
use App\Enums\Currency;
use App\Enums\EuroTwoRoomChoice;
use App\Enums\Housing;
use App\Exceptions\ModelFailed;
use App\Models\Criterion;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use App\Services\Descriptions\ConfirmDraft;
use App\Services\Descriptions\DescribedWish;
use App\Services\Descriptions\Description;
use Illuminate\Support\Facades\Exceptions;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Fakes\FakeDescriptionReader;

// The bot has shown how it understood the description: the person confirms it or corrects it

const UNDERSTOOD = 'Двокімнатна в Одесі, бажано посудомийна машина';

function pressConfirm(SearchDraft $draft, ?string $version = null): FakeNutgram
{
    return press("draft:confirm:{$draft->id}:".($version ?? $draft->version()));
}

function dishwasher(bool $required): DescribedWish
{
    return new DescribedWish('Є посудомийна машина', null, 'Чи є посудомийна машина?', Answer::Yes, $required);
}

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->odesa = cityWithFeed('Одеса');
    $this->draft = SearchDraft::factory()->create([
        'user_id' => $this->user->id,
        'text' => UNDERSTOOD,
        'city_id' => $this->odesa->id,
        'description' => FakeDescriptionReader::description(roomsMin: 2, roomsMax: 2, wishes: [dishwasher(required: false)]),
    ]);
});

it('corrects by a message and keeps the rest', function () {
    $reader = modelUnderstands(FakeDescriptionReader::description(roomsMin: 2, roomsMax: 2, wishes: [dishwasher(required: true)]));

    say('посудомийна обовьязково')
        ->assertReply('sendChatAction', index: 0)
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "<b>Обов'язково:</b>\n• Є посудомийна машина"), 1);

    // the model reads everything again, so the next correction may refer to this one
    expect($reader->texts)->toBe([UNDERSTOOD."\nВиправлення: посудомийна обовьязково"])
        ->and($this->draft->refresh()->text)->toBe($reader->texts[0])
        ->and($this->draft->description->wishes[0]->required)->toBeTrue()
        ->and(Search::count())->toBe(0);
});

it('takes a very short correction', function () {
    $reader = modelUnderstands(FakeDescriptionReader::description(priceMax: 17000));

    say('до 17')->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Ціна: до 17 000 грн'), 1);

    expect($reader->texts)->toHaveCount(1);
});

it('adds corrections up beyond the length of one message', function () {
    $this->draft->update(['text' => str_repeat('і', 1000)]);
    modelUnderstands(FakeDescriptionReader::description());

    say(str_repeat('ї', 1000));

    expect(mb_strlen($this->draft->refresh()->text))->toBeGreaterThan(2000);
});

it('asks for the city when a correction changes it to an unknown one', function () {
    modelUnderstands(FakeDescriptionReader::description(cities: ['Київ']));

    say('ні, в Києві')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'У місті Київ я ще не шукаю.'), 1);

    expect($this->draft->refresh()->city_id)->toBeNull();
});

it('does not lose what was understood when a correction is of no use', function (Description|ModelFailed $result, Closure $answer) {
    Exceptions::fake();
    modelUnderstands($result);
    $before = $this->draft->getAttributes();

    say('краще щось інше')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), $answer()), 1);

    expect($this->draft->refresh()->only('text', 'city_id'))->toBe(['text' => $before['text'], 'city_id' => $before['city_id']])
        ->and($this->draft->description->wishes)->toHaveCount(1);
})->with([
    'the model failed' => [new ModelFailed('Overloaded.'), fn () => __('draft.failed_change')],
    'a house' => [fn () => FakeDescriptionReader::description(housing: Housing::House), fn () => __('draft.other_housing')],
    'not a search' => [fn () => FakeDescriptionReader::description(isSearch: false), fn () => __('draft.not_change')."\n\n<b>Зрозумів так</b>"],
    'chatter after a description' => [fn () => FakeDescriptionReader::description(lastLineCounts: false), fn () => __('draft.not_change')."\n\n<b>Зрозумів так</b>"],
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
        // Nobody has searched in this city before. And the menu offers to see the search now, not to create one
        ->assertReply('sendMessage', ['text' => __('draft.confirmed')."\n\nЗараз збираю оголошення в цьому місті, це може тривати кілька годин. Що підходить, надсилатиму одразу."], 2)
        ->assertRaw(fn ($request) => $request->getRaw('reply_markup')['keyboard'][0][0]['text'] === 'Мій пошук', 2);

    $search = Search::active()->sole();
    $wishes = $search->wishes->map(fn ($wish) => [$wish->wish, $wish->criterion->question, $wish->expected, $wish->required]);

    expect($search)
        ->user_id->toBe($this->user->id)
        ->city_id->toBe($this->odesa->id)
        ->text->toBe(UNDERSTOOD)
        ->price_max->toBe(400)
        ->price_currency->toBe(Currency::Usd)
        ->rooms_min->toBe(1)
        ->rooms_max->toBe(2)
        ->euro_two_room->toBe(EuroTwoRoomChoice::Reject)
        ->floor_min->toBe(2)
        ->floor_max->toBe(9)
        ->not_last_floor->toBeTrue()
        ->area_min->toBe(40)
        ->area_max->toBe(60);
    expect($wishes->all())->toBe([
        ['Є посудомийна машина', 'Чи є посудомийна машина?', Answer::Yes, false],
        ['Можна з котом', 'Чи можна жити з котом?', Answer::Yes, true],
        ['Без комісії', 'Чи треба платити комісію?', Answer::No, true],
    ]);
    // the known question is not added twice
    expect(Criterion::count())->toBe(3)
        ->and(SearchDraft::count())->toBe(0);
});

it('does not confirm by an old button what the person has not seen there', function () {
    $old = $this->draft->version();
    modelUnderstands(FakeDescriptionReader::description(priceMax: 17000));
    say('до 17');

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
        public function read(string $text, ?User $user = null, ?string $model = null, ?Description $current = null): Description
        {
            app(ConfirmDraft::class)->confirm(SearchDraft::sole());

            return FakeDescriptionReader::description(priceMax: 1);
        }
    });

    say('до 1 гривні')->assertReply('sendMessage', ['text' => __('draft.late')], 1);

    expect(SearchDraft::count())->toBe(0)
        ->and(Search::sole()->price_max)->toBeNull();
});
