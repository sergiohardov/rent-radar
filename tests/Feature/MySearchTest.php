<?php

use App\Matching\EuroTwoRoomChoice;
use App\Matching\SearchStatus;
use App\Models\City;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Models\User;
use App\Money\Currency;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Testing\FakeNutgram;

/**
 * A person with this Telegram id writes to the bot or presses a button of the menu: for Telegram it is the same.
 */
function write(int $telegramId, string $text, ChatType $chat = ChatType::PRIVATE): FakeNutgram
{
    return app(Nutgram::class)->hearMessage([
        'text' => $text,
        'from' => ['id' => $telegramId, 'first_name' => 'Олена'],
        'chat' => ['id' => $telegramId, 'type' => $chat->value],
    ])->reply();
}

/**
 * @param  array<string, mixed>  $conditions
 */
function searchOf(int $telegramId, array $conditions = []): Search
{
    return Search::factory()
        ->for(User::factory()->state(['telegram_id' => $telegramId]))
        ->for(City::factory()->state(['name' => 'Одеса']))
        ->create($conditions);
}

it('shows what the bot is looking for', function () {
    $search = searchOf(1, [
        'price_max' => 15000, 'rooms_min' => 2, 'rooms_max' => 2, 'floor_max' => 10,
        'euro_two_room' => EuroTwoRoomChoice::Reject,
    ]);
    SearchCriterion::factory()->create(['search_id' => $search->id, 'wish' => 'Можна з котом', 'required' => true]);
    SearchCriterion::factory()->create(['search_id' => $search->id, 'wish' => 'Вода без світла', 'required' => true]);
    SearchCriterion::factory()->create(['search_id' => $search->id, 'wish' => 'Посудомийна машина']);

    write(1, 'Мій пошук')->assertCalled('sendMessage')->assertReply('sendMessage', [
        'parse_mode' => 'HTML',
        'text' => <<<'TEXT'
            <b>Шукаю для вас квартиру</b>

            Місто: Одеса
            Кімнати: 2, без євродвушок
            Ціна: до 15 000 грн
            Поверх: не вище 10
            Площа: будь-яка

            <b>Обов'язково:</b>
            • Можна з котом
            • Вода без світла

            <b>Бажано:</b>
            • Посудомийна машина

            Якщо в оголошенні чогось не вказано, я все одно його надішлю з позначкою.
            TEXT,
    ]);
});

it('says that a condition the person did not set may be anything', function () {
    searchOf(1);

    write(1, 'Мій пошук')->assertReplyText(<<<'TEXT'
        <b>Шукаю для вас квартиру</b>

        Місто: Одеса
        Кімнати: будь-яка кількість
        Ціна: будь-яка
        Поверх: будь-який
        Площа: будь-яка

        Якщо в оголошенні чогось не вказано, я все одно його надішлю з позначкою.
        TEXT);
});

it('words every kind of limit', function (array $conditions, string $line) {
    searchOf(1, $conditions);

    write(1, 'Мій пошук')->assertRaw(fn ($request) => in_array($line, explode("\n", $request->getRaw('text')), true));
})->with([
    [['rooms_min' => 2], 'Кімнати: від 2'],
    [['rooms_max' => 3], 'Кімнати: до 3'],
    [['rooms_min' => 1, 'rooms_max' => 2], 'Кімнати: від 1 до 2'],
    [['price_max' => 400, 'price_currency' => Currency::Usd], 'Ціна: до 400 $'],
    [['floor_min' => 2], 'Поверх: не нижче 2'],
    [['floor_min' => 2, 'floor_max' => 9], 'Поверх: від 2 до 9'],
    [['floor_min' => 2, 'not_last_floor' => true], 'Поверх: не нижче 2, крім останнього'],
    [['not_last_floor' => true], 'Поверх: будь-який, крім останнього'],
    [['area_min' => 40], 'Площа: від 40 м²'],
    [['area_max' => 60], 'Площа: до 60 м²'],
    [['area_min' => 40, 'area_max' => 60], 'Площа: від 40 до 60 м²'],
]);

it('says when the search is paused', function () {
    searchOf(1, ['status' => SearchStatus::Paused]);

    write(1, 'Мій пошук')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Пошук на паузі</b>'));
});

it('does not let the words of a person break the markup', function () {
    SearchCriterion::factory()->create(['search_id' => searchOf(1)->id, 'wish' => 'Ціна <b>без торгу']);

    write(1, 'Мій пошук')->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• Ціна &lt;b&gt;без торгу'));
});

it('says that there is no search yet and shows nobody else\'s', function () {
    searchOf(2);
    User::factory()->create(['telegram_id' => 1]);

    write(1, 'Мій пошук')->assertReplyText(__('search.none'));
});

it('shows a search only to people inside', function () {
    write(1, 'Мій пошук')->assertCalled('sendMessage')->assertReplyText(__('bot.closed'));
});

it('keeps the search out of group chats', function () {
    searchOf(1);

    write(1, 'Мій пошук', ChatType::GROUP)->assertNoReply();
});

it('gives the menu to a person who is inside', function (string $button, bool $hasSearch) {
    $user = User::factory()->create(['telegram_id' => 1]);
    $hasSearch && Search::factory()->for($user)->create();

    write(1, '/start')->assertRaw(function ($request) use ($button) {
        $keyboard = $request->getRaw('reply_markup');

        return ($keyboard['keyboard'][0][0]['text'] ?? null) === $button && $keyboard['is_persistent'];
    });
})->with([['Мій пошук', true], ['Створити пошук', false]]);
