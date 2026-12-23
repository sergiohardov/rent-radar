<?php

use App\Ai\ModelFailed;
use App\Descriptions\DescribedWish;
use App\Descriptions\Description;
use App\Descriptions\DescriptionReader;
use App\Descriptions\DraftStep;
use App\Descriptions\Housing;
use App\Descriptions\MentionedPlace;
use App\Matching\EuroTwoRoomChoice;
use App\Models\City;
use App\Models\Criterion;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use App\Questions\Answer;
use App\Sources\SourceName;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Testing\FakeNutgram;
use SergiX44\Nutgram\Testing\RequestData;
use Tests\Fakes\FakeDescriptionReader;

const DESCRIPTION = 'Двокімнатна в Одесі, до 15 тисяч гривень, можна з котом';

/**
 * A person with the Telegram id 1 sends a message.
 *
 * @param  string|array<string, mixed>  $message  a text, or a whole message as Telegram describes it
 */
function tell(string|array $message): FakeNutgram
{
    return app(Nutgram::class)->hearMessage([
        'from' => ['id' => 1, 'first_name' => 'Олена'],
        'chat' => ['id' => 1, 'type' => 'private'],
        ...(is_string($message) ? ['text' => $message] : $message),
    ])->reply();
}

function pressUnderDraft(string $button, int $telegramId = 1): FakeNutgram
{
    return app(Nutgram::class)->hearUpdateType(UpdateType::CALLBACK_QUERY, [
        'from' => ['id' => $telegramId, 'first_name' => 'Олена'],
        'message' => ['message_id' => 77, 'date' => 1, 'chat' => ['id' => $telegramId, 'type' => 'private']],
        'data' => $button,
    ])->reply();
}

/** The model will understand the messages like this, one after another */
function modelSays(Description|ModelFailed ...$results): FakeDescriptionReader
{
    app()->instance(DescriptionReader::class, $reader = new FakeDescriptionReader(...$results));

    return $reader;
}

/** @return list<string> */
function draftButtons(RequestData $request): array
{
    $markup = $request->getRaw('reply_markup');
    $markup = is_string($markup) ? json_decode($markup, true) : $markup;

    return collect($markup['inline_keyboard'])->flatten(1)->pluck('text')->all();
}

/** A city where a site is read */
function cityWithFeed(string $name): City
{
    $city = City::factory()->create(['name' => $name]);
    $city->feeds()->create(['source' => SourceName::DimRia, 'params' => []]);

    return $city;
}

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->odesa = cityWithFeed('Одеса');
    $this->draft = fn (array $columns = []) => SearchDraft::factory()->create(['user_id' => $this->user->id, ...$columns]);
});

it('asks to describe the flat and waits', function () {
    tell('Створити пошук')
        ->assertCalled('sendMessage')
        ->assertReplyText(__('draft.ask', ['max' => 1000]));

    expect(SearchDraft::sole())
        ->user_id->toBe($this->user->id)
        ->text->toBeNull();
});

it('shows how it has understood the description', function () {
    $cat = Criterion::factory()->create();
    ($this->draft)();
    $reader = modelSays(FakeDescriptionReader::description(
        priceMax: 15000, roomsMin: 2, roomsMax: 2, euroTwoRoom: EuroTwoRoomChoice::Reject, floorMax: 10,
        places: [new MentionedPlace('район Сахарова', 'посёлок <Котовского>', wanted: true), new MentionedPlace('Черёмушки', null, wanted: false)],
        wishes: [
            new DescribedWish('Можна з котом', $cat->id, 'Чи можна жити з котом?', Answer::Yes, required: true),
            new DescribedWish('Без комісії', null, 'Чи треба платити комісію?', Answer::No, required: false),
        ],
        unclear: ['тихий двор', 'уютная'],
    ));

    tell('  '.DESCRIPTION.'  ')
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
            • район Сахарова (посёлок &lt;Котовского&gt;)
            • крім: Черёмушки

            Враховувати місце я ще вчуся: поки що шукатиму по всьому місту.

            В оголошеннях цього не перевірити: тихий двор; уютная.

            Якщо все правильно, натисніть «Підтвердити».
            Якщо щось не так, просто напишіть, що змінити, наприклад: «до 17 тисяч» або «посудомийна машина обов'язково».
            TEXT], 1)
        ->assertRaw(fn ($request) => draftButtons($request) === ['Підтвердити', 'Скасувати'], 1);

    expect($reader->texts)->toBe([DESCRIPTION])
        ->and(SearchDraft::sole())->text->toBe(DESCRIPTION)->city_id->toBe($this->odesa->id)
        // it is not a search yet: the person has not confirmed it
        ->and(Search::count())->toBe(0);
});

it('keeps what the model understood and does not pay again', function () {
    ($this->draft)();
    $description = FakeDescriptionReader::description(
        priceMax: 400, places: [new MentionedPlace('Аркадія', null, wanted: true)],
        wishes: [new DescribedWish('Є ліфт', null, 'Чи є ліфт?', Answer::Yes, required: true)],
    );
    $reader = modelSays($description);

    tell(DESCRIPTION);
    tell('Створити пошук')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Зрозумів так</b>'));

    expect($reader->texts)->toHaveCount(1)
        ->and(SearchDraft::sole()->description)->toEqual($description);
});

it('refuses what it cannot read and waits for another try', function (string|array $message, string $answer) {
    ($this->draft)();
    $reader = modelSays();

    tell($message)->assertCalled('sendMessage')->assertReplyText($answer);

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
    modelSays(FakeDescriptionReader::description());

    tell(str_repeat('🏠', 1000));

    expect(mb_strlen(SearchDraft::sole()->text))->toBe(1000);
});

it('says what it does not look for and waits for another description', function (array $understood, string $answer) {
    ($this->draft)();
    modelSays(FakeDescriptionReader::description(...$understood));

    tell('Яка сьогодні погода?')
        ->assertReply('sendMessage', ['text' => __($answer)], 1)
        ->assertRaw(fn ($request) => draftButtons($request) === ['Скасувати'], 1);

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
    $reader = modelSays(new ModelFailed('Overloaded.'), FakeDescriptionReader::description());

    tell(DESCRIPTION)
        ->assertReply('sendMessage', ['text' => __('draft.failed')], 1)
        ->assertRaw(fn ($request) => draftButtons($request) === ['Спробувати ще раз', 'Написати інакше', 'Скасувати'], 1);
    pressUnderDraft("draft:retry:{$draft->id}")
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertReply('sendChatAction', index: 1)
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Зрозумів так</b>'), 2);

    Exceptions::assertReported(ModelFailed::class);
    expect($reader->texts)->toBe([DESCRIPTION, DESCRIPTION]);
});

it('does not read again what is read already', function () {
    $draft = ($this->draft)(['text' => DESCRIPTION, 'description' => FakeDescriptionReader::description(), 'city_id' => $this->odesa->id]);
    $reader = modelSays();

    pressUnderDraft("draft:retry:{$draft->id}")
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Зрозумів так</b>'), 1);

    expect($reader->texts)->toBe([]);
});

it('does not read two messages at once', function () {
    $draft = ($this->draft)();
    $reader = modelSays(FakeDescriptionReader::description());
    Cache::lock("read-draft:{$draft->id}", 60)->get();

    tell(DESCRIPTION)->assertReply('sendMessage', ['text' => __('draft.busy')], 1);

    expect($reader->texts)->toBe([]);
});

it('asks for the city when there is not exactly one it knows', function (array $cities, string $question, array $buttons) {
    cityWithFeed('Київ');
    // A city without sites is not offered
    City::factory()->create(['name' => 'Луцьк']);
    ($this->draft)();
    modelSays(FakeDescriptionReader::description(cities: $cities));

    tell('Двушка до 15 тысяч')
        ->assertReply('sendMessage', ['text' => "{$question}\n\nЗараз я шукаю тут: Київ, Одеса. Натисніть кнопку або напишіть місто."], 1)
        ->assertRaw(fn ($request) => draftButtons($request) === [...$buttons, 'Написати інакше', 'Скасувати'], 1);

    expect(SearchDraft::sole())->step()->toBe(DraftStep::City);
})->with([
    'none' => [[], 'У якому місті шукати?', ['Київ', 'Одеса']],
    'unknown' => [['Луцьк'], 'У місті Луцьк я ще не шукаю.', ['Київ', 'Одеса']],
    'several' => [['Одеса', 'Луцьк'], 'Ви назвали кілька міст: Одеса, Луцьк. Один пошук - одне місто, оберіть його.', ['Одеса']],
]);

it('takes the city from a button without the model', function () {
    $draft = ($this->draft)(['text' => 'Двушка до 15 тысяч', 'description' => FakeDescriptionReader::description(cities: [])]);
    $reader = modelSays();

    pressUnderDraft("draft:city:{$draft->id}:{$this->odesa->id}")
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

    pressUnderDraft("draft:city:{$draft->id}:{$lutsk->id}");

    expect($draft->refresh()->city_id)->toBeNull();
});

it('takes the city from a message, however short', function () {
    ($this->draft)(['text' => 'Двушка до 15 тысяч', 'description' => FakeDescriptionReader::description(cities: [])]);
    $reader = modelSays(FakeDescriptionReader::description());

    tell('Одесса')->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Місто: Одеса'), 1);

    expect($reader->texts)->toBe(["Двушка до 15 тысяч\nМісто: Одесса"])
        ->and(SearchDraft::sole()->city_id)->toBe($this->odesa->id);
});

it('asks for the city again when the answer is about something else', function (array $understood) {
    ($this->draft)(['text' => 'Двушка до 15 тысяч', 'description' => FakeDescriptionReader::description(cities: [], priceMax: 15000)]);
    modelSays(FakeDescriptionReader::description(...$understood));

    tell('а що ти вмієш?')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'У якому місті шукати?'), 1);

    expect(SearchDraft::sole())
        ->text->toBe('Двушка до 15 тысяч')
        ->description->priceMax->toBe(15000);
})->with(['no city' => [['cities' => []]], 'not a search' => [['isSearch' => false, 'cities' => []]]]);

it('takes a description sent again after a failure', function () {
    ($this->draft)(['text' => 'Двушка']);
    $reader = modelSays(FakeDescriptionReader::description());

    tell(DESCRIPTION);

    expect($reader->texts)->toBe([DESCRIPTION])
        ->and(SearchDraft::sole()->text)->toBe(DESCRIPTION);
});

it('lets the person write it again', function () {
    $draft = ($this->draft)(['text' => DESCRIPTION, 'description' => FakeDescriptionReader::description(), 'city_id' => $this->odesa->id]);

    pressUnderDraft("draft:rewrite:{$draft->id}")
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertReply('editMessageText', ['message_id' => 77, 'text' => __('draft.ask', ['max' => 1000])], 1);

    expect($draft->refresh()->only('text', 'description', 'city_id'))->toBe(['text' => null, 'description' => null, 'city_id' => null]);
});

it('cancels, and the next message is not a description', function () {
    $draft = ($this->draft)();

    pressUnderDraft("draft:cancel:{$draft->id}")->assertReply('editMessageText', ['text' => __('draft.canceled')], 1);
    tell(DESCRIPTION)->assertReplyText(__('bot.hint.create_search'));

    expect(SearchDraft::count())->toBe(0);
});

it('does not let anyone touch the draft of another person', function (string $button) {
    $draft = ($this->draft)(['text' => DESCRIPTION]);
    User::factory()->create(['telegram_id' => 666]);
    $reader = modelSays();

    pressUnderDraft(sprintf($button, $draft->id), telegramId: 666)
        ->assertCalled('editMessageText', 0)
        ->assertReply('answerCallbackQuery', ['text' => 'Цього опису вже немає'], 0);

    expect($draft->fresh()?->text)->toBe(DESCRIPTION)
        ->and($reader->texts)->toBe([]);
})->with(['draft:retry:%d', 'draft:city:%d:1', 'draft:confirm:%d:abc', 'draft:rewrite:%d', 'draft:cancel:%d']);

it('shows the search instead of creating a second one', function () {
    Search::factory()->for($this->user)->create();

    tell('Створити пошук')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Шукаю для вас квартиру</b>'));

    expect(SearchDraft::count())->toBe(0);
});

it('never keeps two drafts of one person', function () {
    ($this->draft)();
    ($this->draft)();
})->throws(UniqueConstraintViolationException::class);
