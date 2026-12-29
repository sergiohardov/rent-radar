<?php

use App\Enums\Answer;
use App\Enums\DraftStep;
use App\Enums\EuroTwoRoomChoice;
use App\Enums\Housing;
use App\Enums\PlaceKind;
use App\Exceptions\ModelFailed;
use App\Models\City;
use App\Models\Criterion;
use App\Models\Place;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use App\Services\Descriptions\DescribedWish;
use App\Services\Descriptions\MentionedPlace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Tests\Fakes\FakeDescriptionReader;

const DESCRIPTION = 'Двокімнатна в Одесі, до 15 тисяч гривень, можна з котом';

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->odesa = cityWithFeed('Одеса');
    foreach (['Садова вулиця', 'Нова вулиця'] as $street) {
        Place::factory()->for($this->odesa)->create(['name' => $street])->addName($street);
    }
    $this->draft = fn (array $columns = []) => SearchDraft::factory()->create(['user_id' => $this->user->id, ...$columns]);
});

it('asks to describe the flat and waits', function () {
    say('Створити пошук')
        ->assertCalled('sendMessage')
        ->assertReplyText(__('draft.ask', ['max' => 1000]));

    expect(SearchDraft::sole())
        ->user_id->toBe($this->user->id)
        ->text->toBeNull();
});

it('shows how it has understood the description', function () {
    $cat = Criterion::factory()->create();
    ($this->draft)();
    $reader = modelUnderstands(FakeDescriptionReader::description(
        priceMax: 15000, roomsMin: 2, roomsMax: 2, euroTwoRoom: EuroTwoRoomChoice::Reject, floorMax: 10,
        places: [new MentionedPlace('Садова', 'посёлок <Котовского>', wanted: true, kind: PlaceKind::Street), new MentionedPlace('Нова', null, wanted: false, kind: PlaceKind::Street)],
        wishes: [
            new DescribedWish('Можна з котом', $cat->id, 'Чи можна жити з котом?', Answer::Yes, required: true),
            new DescribedWish('Без комісії', null, 'Чи треба платити комісію?', Answer::No, required: false),
        ],
        unclear: ['тихий двор', 'уютная'],
    ));

    say('  '.DESCRIPTION.'  ')
        ->assertReply('sendChatAction', ['action' => 'typing'], 0)
        ->assertReply('sendMessage', ['parse_mode' => 'HTML', 'text' => <<<'TEXT'
            <b>Зрозумів так</b>

            Місто: Одеса
            Кімнати: 2, без євродвушок
            Ціна: до 15 000 грн
            Поверх: не вище 10
            Площа: будь-яка

            <b>Обов'язково:</b>
            • Можна з котом

            <b>Бажано:</b>
            • Без комісії

            <b>Де саме:</b>
            • Садова вулиця
            • крім: Нова вулиця

            В оголошеннях цього не перевірити: тихий двор; уютная.

            Якщо все правильно, натисніть «Підтвердити».
            Якщо щось не так, просто напишіть, що змінити, наприклад: «до 17 тисяч» або «посудомийна машина обов'язково».
            TEXT], 1)
        ->assertRaw(fn ($request) => array_keys(buttonsIn($request)) === ['Підтвердити', 'Скасувати', 'Змінити вручну'], 1);

    expect($reader->texts)->toBe([DESCRIPTION])
        ->and(SearchDraft::sole())->text->toBe(DESCRIPTION)->city_id->toBe($this->odesa->id)
        // it is not a search yet: the person has not confirmed it
        ->and(Search::count())->toBe(0);
});

it('keeps what the model understood and does not pay again', function () {
    ($this->draft)();
    $description = FakeDescriptionReader::description(
        priceMax: 400, places: [new MentionedPlace('Садова', null, wanted: true, kind: PlaceKind::Street)],
        wishes: [new DescribedWish('Є ліфт', null, 'Чи є ліфт?', Answer::Yes, required: true)],
    );
    $reader = modelUnderstands($description);

    say(DESCRIPTION);
    say('Створити пошук')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Зрозумів так</b>'));

    expect($reader->texts)->toHaveCount(1)
        ->and(SearchDraft::sole()->description->withPlaces([]))->toEqual($description->withPlaces([]))
        ->and(SearchDraft::sole()->description->places[0]->mention)->toBe('Садова');
});

it('refuses what it cannot read and waits for another try', function (string|array $message, string $answer) {
    ($this->draft)();
    $reader = modelUnderstands();

    say($message)->assertCalled('sendMessage')->assertReplyText($answer);

    expect($reader->texts)->toBe([])
        ->and(SearchDraft::sole()->step())->toBe(DraftStep::Describe);
})->with([
    'too short' => ['Привіт!', fn () => __('draft.too_short')],
    'too long' => [str_repeat('і', 1001), fn () => __('draft.too_long', ['length' => 1001, 'max' => 1000])],
    'a photo' => [['photo' => [['file_id' => 'a', 'file_unique_id' => 'b', 'width' => 1, 'height' => 1]]], fn () => __('draft.only_text')],
    'a voice' => [['voice' => ['file_id' => 'a', 'file_unique_id' => 'b', 'duration' => 1]], fn () => __('draft.only_text')],
]);

it('takes the longest description, emoji too', function () {
    ($this->draft)();
    modelUnderstands(FakeDescriptionReader::description());

    say(str_repeat('🏠', 1000));

    expect(mb_strlen(SearchDraft::sole()->text))->toBe(1000);
});

it('says what it does not look for and waits for another description', function (array $understood, string $answer) {
    ($this->draft)();
    modelUnderstands(FakeDescriptionReader::description(...$understood));

    say('Яка сьогодні погода?')
        ->assertReply('sendMessage', ['text' => __($answer)], 1)
        ->assertRaw(fn ($request) => array_keys(buttonsIn($request)) === ['Скасувати'], 1);

    expect(SearchDraft::sole()->step())->toBe(DraftStep::Describe);
})->with([
    'not a search' => [['isSearch' => false], 'draft.not_search'],
    'a house' => [['housing' => Housing::House], 'draft.other_housing'],
    'a room' => [['housing' => Housing::Room], 'draft.other_housing'],
    'by the day' => [['housing' => Housing::Daily], 'draft.other_housing'],
]);

it('keeps the text when the model fails, and reads it on another try', function () {
    Exceptions::fake();
    $draft = ($this->draft)();
    $reader = modelUnderstands(new ModelFailed('Overloaded.'), FakeDescriptionReader::description());

    say(DESCRIPTION)
        ->assertReply('sendMessage', ['text' => __('draft.failed')], 1)
        ->assertRaw(fn ($request) => array_keys(buttonsIn($request)) === ['Спробувати ще раз', 'Написати інакше', 'Скасувати'], 1);
    press("draft:retry:{$draft->id}")
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertReply('sendChatAction', index: 1)
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Зрозумів так</b>'), 2);

    Exceptions::assertReported(ModelFailed::class);
    expect($reader->texts)->toBe([DESCRIPTION, DESCRIPTION]);
});

it('does not read again what is read already', function () {
    $draft = ($this->draft)(['text' => DESCRIPTION, 'description' => FakeDescriptionReader::description(), 'city_id' => $this->odesa->id]);
    $reader = modelUnderstands();

    press("draft:retry:{$draft->id}")
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Зрозумів так</b>'), 1);

    expect($reader->texts)->toBe([]);
});

it('does not read two messages at once', function () {
    $draft = ($this->draft)();
    $reader = modelUnderstands(FakeDescriptionReader::description());
    Cache::lock("read-draft:{$draft->id}", 60)->get();

    say(DESCRIPTION)->assertReply('sendMessage', ['text' => __('draft.busy')], 1);

    expect($reader->texts)->toBe([]);
});

it('asks for the city when there is not exactly one it knows', function (array $cities, string $question, array $buttons) {
    cityWithFeed('Київ');
    // A city without sites is not offered
    City::factory()->create(['name' => 'Луцьк']);
    ($this->draft)();
    modelUnderstands(FakeDescriptionReader::description(cities: $cities));

    say('Двушка до 15 тысяч')
        ->assertReply('sendMessage', ['text' => "{$question}\n\nНатисніть кнопку або напишіть місто."], 1)
        ->assertRaw(fn ($request) => array_keys(buttonsIn($request)) === [...$buttons, 'Написати інакше', 'Скасувати'], 1);

    expect(SearchDraft::sole())->step()->toBe(DraftStep::City);
})->with([
    'none' => [[], 'У якому місті шукати?', ['Київ', 'Одеса']],
    'unknown' => [['Луцьк'], 'У місті Луцьк я ще не шукаю.', ['Київ', 'Одеса']],
    'several' => [['Одеса', 'Луцьк'], 'Ви назвали кілька міст: Одеса, Луцьк. Один пошук - одне місто, оберіть його.', ['Одеса']],
]);

it('offers not more than six cities', function () {
    foreach (['Київ', 'Львів', 'Дніпро', 'Харків', 'Вінниця', 'Полтава', 'Луцьк'] as $name) {
        cityWithFeed($name);
    }
    ($this->draft)();
    modelUnderstands(FakeDescriptionReader::description(cities: []));

    say('Двушка до 15 тысяч')
        ->assertRaw(fn ($request) => count(buttonsIn($request)) === 6 + count(['Написати інакше', 'Скасувати']), 1);
});

it('takes the city from a button without the model', function () {
    $draft = ($this->draft)(['text' => 'Двушка до 15 тысяч', 'description' => FakeDescriptionReader::description(cities: [])]);
    $reader = modelUnderstands();

    press("draft:city:{$draft->id}:{$this->odesa->id}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Місто: Одеса'), 1);

    expect($draft->refresh())
        ->city_id->toBe($this->odesa->id)
        // a correction later makes the model read the text again, the city must be there
        ->text->toBe("Двушка до 15 тысяч\nМісто: Одеса")
        ->and($reader->texts)->toBe([]);
});

it('does not take a city it does not search in', function () {
    $draft = ($this->draft)(['text' => 'Двушка до 15 тысяч', 'description' => FakeDescriptionReader::description(cities: [])]);
    $lutsk = City::factory()->create();

    press("draft:city:{$draft->id}:{$lutsk->id}");

    expect($draft->refresh()->city_id)->toBeNull();
});

it('takes the city from a message, however short', function () {
    ($this->draft)(['text' => 'Двушка до 15 тысяч', 'description' => FakeDescriptionReader::description(cities: [])]);
    $reader = modelUnderstands(FakeDescriptionReader::description());

    say('Одесса')->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Місто: Одеса'), 1);

    expect($reader->texts)->toBe(["Двушка до 15 тысяч\nМісто: Одесса"])
        ->and(SearchDraft::sole()->city_id)->toBe($this->odesa->id);
});

it('asks for the city again when the answer is about something else', function (array $understood) {
    ($this->draft)(['text' => 'Двушка до 15 тысяч', 'description' => FakeDescriptionReader::description(cities: [], priceMax: 15000)]);
    modelUnderstands(FakeDescriptionReader::description(...$understood));

    say('а що ти вмієш?')->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'У якому місті шукати?'), 1);

    expect(SearchDraft::sole())
        ->text->toBe('Двушка до 15 тысяч')
        ->description->priceMax->toBe(15000);
})->with(['no city' => [['cities' => []]], 'not a search' => [['isSearch' => false, 'cities' => []]]]);

it('takes a description sent again after a failure', function () {
    ($this->draft)(['text' => 'Двушка']);
    $reader = modelUnderstands(FakeDescriptionReader::description());

    say(DESCRIPTION);

    expect($reader->texts)->toBe([DESCRIPTION])
        ->and(SearchDraft::sole()->text)->toBe(DESCRIPTION);
});

it('lets the person write it again', function () {
    $draft = ($this->draft)(['text' => DESCRIPTION, 'description' => FakeDescriptionReader::description(), 'city_id' => $this->odesa->id]);

    press("draft:rewrite:{$draft->id}")
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertReply('editMessageText', ['message_id' => 77, 'text' => __('draft.ask', ['max' => 1000])], 1);

    expect($draft->refresh()->only('text', 'description', 'city_id'))->toBe(['text' => null, 'description' => null, 'city_id' => null]);
});

it('cancels, and the next message is not a description', function () {
    $draft = ($this->draft)();

    press("draft:cancel:{$draft->id}")->assertReply('editMessageText', ['text' => __('draft.canceled')], 1);
    say(DESCRIPTION)->assertReplyText(__('bot.hint.create_search'));

    expect(SearchDraft::count())->toBe(0);
});

it('does not let anyone touch the draft of another person', function (string $button) {
    $draft = ($this->draft)(['text' => DESCRIPTION]);
    User::factory()->create(['telegram_id' => 666]);
    $reader = modelUnderstands();

    press(sprintf($button, $draft->id), telegramId: 666)
        ->assertCalled('editMessageText', 0)
        ->assertReply('answerCallbackQuery', ['text' => 'Цього опису вже немає'], 0);

    expect($draft->fresh()?->text)->toBe(DESCRIPTION)
        ->and($reader->texts)->toBe([]);
})->with(['draft:retry:%d', 'draft:city:%d:1', 'draft:confirm:%d:abc', 'draft:rewrite:%d', 'draft:cancel:%d']);

it('shows the search instead of creating a second one', function () {
    Search::factory()->for($this->user)->create();

    say('Створити пошук')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Шукаю для вас квартиру</b>'));

    expect(SearchDraft::count())->toBe(0);
});

it('never keeps two drafts of one person', function () {
    ($this->draft)();
    ($this->draft)();
})->throws(UniqueConstraintViolationException::class);
