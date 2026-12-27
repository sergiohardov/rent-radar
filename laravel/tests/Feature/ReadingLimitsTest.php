<?php

use App\Enums\DraftStep;
use App\Enums\SearchStatus;
use App\Exceptions\ModelFailed;
use App\Mail\DailyLimitMail;
use App\Models\ModelCall;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\Settings;
use App\Models\User;
use App\Services\Descriptions\ReadingLimits;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Tests\Fakes\FakeDescriptionReader;

// How often the model reads what people write to the bot

const FLAT = 'Двокімнатна в Одесі до 15 тисяч гривень';

beforeEach(function () {
    // Noon in Kyiv, so that nothing here crosses midnight by accident
    $this->travelTo('2026-12-24 10:00:00');
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->odesa = cityWithFeed('Одеса');
    $this->draft = fn (array $columns = []) => SearchDraft::factory()->create(['user_id' => $this->user->id, ...$columns]);
    $this->read = fn (int $times, array $columns = []) => ModelCall::factory($times)->create(['user_id' => $this->user->id, ...$columns]);
});

it('reads twenty messages a day', function () {
    ($this->draft)();
    ($this->read)(ReadingLimits::PER_DAY - 1);
    $reader = modelUnderstands(FakeDescriptionReader::description());

    say(FLAT);
    say('до 17')
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Це денна межа')
            && str_contains($request->getRaw('text'), 'кнопкою «Змінити вручну»')
            // what was understood can still be confirmed or changed without the model
            && array_keys(buttonsIn($request)) === ['Підтвердити', 'Скасувати', 'Змінити вручну'], 1);

    expect($reader->texts)->toBe([FLAT])
        ->and(SearchDraft::sole()->text)->toBe(FLAT);
});

it('keeps the description for tomorrow', function () {
    ($this->draft)();
    ($this->read)(ReadingLimits::PER_DAY);
    $reader = modelUnderstands(FakeDescriptionReader::description());

    say(FLAT)
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Опис збережено')
            && array_key_first(buttonsIn($request)) === 'Спробувати ще раз', 1);
    expect($reader->texts)->toBe([]);

    // 00:30 in Kyiv, in UTC it is still the same day
    $this->travelTo('2026-12-24 22:30:00');
    press('draft:retry:'.SearchDraft::sole()->id);
    expect($reader->texts)->toBe([FLAT]);
});

it('does not count what is not a try of this person', function () {
    ($this->draft)();
    ($this->read)(ReadingLimits::PER_DAY - 1);
    // our failure, yesterday, another person, a listing
    ($this->read)(5, ['failed' => true]);
    ($this->read)(5, ['created_at' => now()->subDay()]);
    ModelCall::factory(5)->create(['user_id' => User::factory()]);
    ModelCall::factory(5)->create();
    $reader = modelUnderstands(FakeDescriptionReader::description());

    say(FLAT);

    expect($reader->texts)->toHaveCount(1);
});

it('does not touch the search and its buttons', function () {
    $search = Search::factory()->for($this->user)->for($this->odesa)->create();
    ($this->read)(ReadingLimits::PER_DAY);

    press("search:pause:{$search->id}");

    expect($search->refresh()->status)->toBe(SearchStatus::Paused);
});

it('takes a break after three messages in a row about something else', function () {
    ($this->draft)();
    $chatter = FakeDescriptionReader::description(isSearch: false);
    $reader = modelUnderstands($chatter, $chatter, $chatter, FakeDescriptionReader::description());

    say('Розкажи анекдот про котів');
    say('А вірш напишеш?');
    say('Яка завтра погода?')->assertReply('sendMessage', ['text' => __('draft.not_search')], 1);
    say(FLAT)->assertReply('sendMessage', ['text' => __('draft.limit.off_topic')], 1);
    expect($reader->texts)->toHaveCount(3)
        ->and(SearchDraft::sole()->step())->toBe(DraftStep::Describe);

    $this->travel(61)->minutes();
    say(FLAT);
    expect($reader->texts)->toHaveCount(4);
});

it('takes the same break when a person chats instead of changing their search', function () {
    $search = Search::factory()->for($this->user)->for($this->odesa)->create(['text' => FLAT]);
    // All the text together is still about a flat
    $chatter = FakeDescriptionReader::description(priceMax: 1, lastLineCounts: false);
    $reader = modelUnderstands($chatter, $chatter, $chatter, FakeDescriptionReader::description(priceMax: 17000));
    press("search:change:{$search->id}");

    say('как дела?')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), __('draft.not_change')."\n\n<b>Зараз пошук такий</b>"), 1);
    say('и че');
    say('розкажи анекдот про котів');
    say('до 17')->assertReply('sendMessage', ['text' => __('draft.limit.off_topic')], 1);
    expect($reader->texts)->toHaveCount(3);

    // the chatter does not stay in the description
    $this->travel(61)->minutes();
    say('до 17');
    expect($reader->texts[3])->toBe(FLAT."\nВиправлення: до 17");
});

it('forgets the chatter once the person describes a flat', function () {
    ($this->draft)();
    $chatter = FakeDescriptionReader::description(isSearch: false);
    $reader = modelUnderstands($chatter, $chatter, FakeDescriptionReader::description(), $chatter, $chatter, FakeDescriptionReader::description());

    foreach (['Розкажи анекдот', 'А вірш напишеш?', FLAT, 'Яка погода завтра?', 'Котра година зараз?', 'до 17'] as $message) {
        say($message);
    }

    expect($reader->texts)->toHaveCount(6);
});

it('stops for everybody when the descriptions of the day have cost too much, and tells the admin once', function () {
    Mail::fake();
    Settings::current()->fill(['technical_email' => 'tech@example.com'])->save();
    ModelCall::factory()->create(['user_id' => User::factory(), 'cost' => 200_000]);
    ($this->draft)();
    $reader = modelUnderstands(FakeDescriptionReader::description());

    say(FLAT)->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'спробуйте завтра')
        && str_contains($request->getRaw('text'), 'Опис збережено'), 1);
    press('draft:retry:'.SearchDraft::sole()->id);

    expect($reader->texts)->toBe([]);
    Mail::assertQueuedCount(1);
    Mail::assertQueued(DailyLimitMail::class, 'tech@example.com');
});

it('reads descriptions when listings have used up their own limit', function () {
    ModelCall::factory()->create(['cost' => 900_000]);
    ($this->draft)();
    $reader = modelUnderstands(FakeDescriptionReader::description());

    say(FLAT);

    expect($reader->texts)->toHaveCount(1);
});

it('counts a failure of the model neither as a try nor as chatter', function () {
    Exceptions::fake();
    ($this->draft)();
    $failure = new ModelFailed('Overloaded.');
    $reader = modelUnderstands($failure, $failure, $failure, $failure, FakeDescriptionReader::description());

    foreach (range(1, 5) as $try) {
        say(FLAT);
    }

    expect($reader->texts)->toHaveCount(5)
        ->and(SearchDraft::sole()->step())->toBe(DraftStep::Confirm);
});
