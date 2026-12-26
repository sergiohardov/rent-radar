<?php

use App\Jobs\TellPlaceAdded;
use App\Models\City;
use App\Models\PlaceRequest;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use App\Places\PlaceKind;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 555]);
    PlaceRequest::ask($this->user, City::factory()->create(), PlaceKind::Complex, 'ЖК «Сезам» <b>');
    $this->job = (new TellPlaceAdded(PlaceRequest::sole(), $this->user))->withFakeQueueInteractions();
    $this->tell = fn () => app()->call($this->job->handle(...));
});

it('tells the person and leaves their search as it is', function () {
    $bot = telegramAnswers();
    $search = Search::factory()->for($this->user)->create();

    ($this->tell)();

    // plain text, so the words of the person need no escaping
    $bot->assertReplyMessage([
        'chat_id' => 555,
        'text' => 'Тепер я знаю «ЖК «Сезам» <b>», ви просили додати це місце. Щоб шукати там, натисніть «Мій пошук», потім «Змінити» і напишіть це місце ще раз.',
    ]);
    expect($search->places()->count())->toBe(0);
});

it('waits while the person describes or changes a search', function () {
    $bot = telegramAnswers();
    SearchDraft::factory()->create(['user_id' => $this->user->id]);

    ($this->tell)();

    $bot->assertNoReply();
    $this->job->assertReleased(delay: 60);
});

it('does not write to those it cannot', function (string $column) {
    $bot = telegramAnswers();
    $this->user->forceFill([$column => now()])->save();

    ($this->tell)();

    $bot->assertNoReply();
})->with(['blocked_at', 'bot_blocked_at']);

it('remembers that the person has blocked the bot', function () {
    telegramAnswers(refusal(403, 'Forbidden: bot was blocked by the user'));

    ($this->tell)();

    expect($this->user->refresh()->bot_blocked_at)->not->toBeNull();
});

it('waits as long as Telegram asks', function () {
    telegramAnswers(refusal(429, 'Too Many Requests', ['retry_after' => 17]));

    ($this->tell)();

    $this->job->assertReleased(delay: 17);
});

it('fails on any other error, so the queue tries again', function () {
    telegramAnswers(refusal(500, 'Internal Server Error'));

    ($this->tell)();
})->throws(TelegramException::class);
