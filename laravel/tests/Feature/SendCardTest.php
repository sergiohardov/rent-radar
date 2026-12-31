<?php

use App\Contracts\CardSender;
use App\Exceptions\BotBlocked;
use App\Exceptions\TelegramDown;
use App\Exceptions\TooManyMessages;
use App\Jobs\SendCard;
use App\Models\Decision;
use App\Models\Feed;
use App\Models\Listing;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use Tests\Fakes\FakeCardSender;

it('sends a card and remembers the message', function () {
    $this->freezeSecond();
    app()->instance(CardSender::class, $sender = new FakeCardSender);
    $decision = Decision::factory()->create();

    SendCard::dispatch($decision);

    expect($sender->sent)->toBe([$decision->id])
        ->and($decision->refresh()->sent_at->equalTo(now()))->toBeTrue()
        ->and($decision->telegram_message_id)->toBe(1001);
});

it('does not send the same card twice', function () {
    app()->instance(CardSender::class, $sender = new FakeCardSender);
    $decision = Decision::factory()->create();

    SendCard::dispatch($decision);
    SendCard::dispatch($decision);

    expect($sender->sent)->toHaveCount(1);
});

it('leaves the card unsent when Telegram fails, so the next try sends it', function () {
    app()->instance(CardSender::class, $sender = new FakeCardSender(new RuntimeException('Telegram is down')));
    $decision = Decision::factory()->create();

    expect(fn () => SendCard::dispatch($decision))->toThrow(RuntimeException::class)
        ->and($decision->refresh()->sent_at)->toBeNull();

    SendCard::dispatch($decision);

    expect($sender->sent)->toHaveCount(1);
});

it('sends one card when a flat suits two searches of the same person', function () {
    app()->instance(CardSender::class, $sender = new FakeCardSender);
    $searches = Search::factory(2)->for(User::factory())->create();
    $listing = Listing::factory()->create();
    [$first, $second] = $searches->map(fn (Search $search) => Decision::factory()->for($search)->for($listing)->create());

    SendCard::dispatch($first);
    SendCard::dispatch($second);

    // the second one points to the same message
    expect($sender->sent)->toBe([$first->id])
        ->and($second->refresh()->telegram_message_id)->toBe(1001)
        ->and($second->sent_at)->not->toBeNull();
});

it('sends the same flat to two people', function () {
    app()->instance(CardSender::class, $sender = new FakeCardSender);
    $listing = Listing::factory()->create();

    Decision::factory(2)->for($listing)->create()->each(fn (Decision $decision) => SendCard::dispatch($decision));

    expect($sender->sent)->toHaveCount(2);
});

it('waits while the person is changing the search', function () {
    $decision = Decision::factory()->create();
    SearchDraft::factory()->create(['user_id' => $decision->search->user_id]);
    $sender = new FakeCardSender;

    $job = (new SendCard($decision))->withFakeQueueInteractions();
    $job->handle($sender);

    $job->assertReleased(60);
    expect($sender->sent)->toBe([]);

    // They have left it halfway: a good flat is gone in hours
    $this->travel(5)->minutes();
    (new SendCard($decision))->handle($sender);

    expect($sender->sent)->toBe([$decision->id]);
});

it('does not wait for another person', function () {
    app()->instance(CardSender::class, $sender = new FakeCardSender);
    SearchDraft::factory()->create();

    SendCard::dispatch(Decision::factory()->create());

    expect($sender->sent)->toHaveCount(1);
});

it('does not write to those who closed the chat after the matching', function (string $close) {
    app()->instance(CardSender::class, $sender = new FakeCardSender);
    $decision = Decision::factory()->create();
    $decision->search->user->{$close}();

    SendCard::dispatch($decision);

    expect($sender->sent)->toBe([])
        ->and($decision->refresh()->sent_at)->toBeNull();
})->with(['an admin' => 'block', 'the person' => 'markBotBlocked']);

it('remembers that the bot is blocked and does not try again', function () {
    app()->instance(CardSender::class, new FakeCardSender(new BotBlocked));
    $decision = Decision::factory()->create();

    $job = (new SendCard($decision))->withFakeQueueInteractions();
    app()->call($job->handle(...));

    $job->assertNotReleased();
    expect($decision->search->user->refresh()->bot_blocked_at)->not->toBeNull()
        ->and($decision->refresh()->sent_at)->toBeNull();
});

it('lets a flat be shown again when its card cannot be sent', function (Closure $trouble) {
    $listing = Listing::factory()->create(['status' => 'active', 'last_checked_at' => now()]);
    $feed = $listing->city->feeds()->create(['source' => $listing->source, 'params' => []]);
    $decision = Decision::factory()->for($listing)->for(Search::factory()->for($listing->city))->create();
    app()->instance(CardSender::class, $trouble($decision, $feed) ?? new FakeCardSender);

    SendCard::dispatch($decision);

    expect($decision->fresh())->toBeNull();
})->with([
    'the site is off' => [function (Decision $decision, Feed $feed) {
        $feed->update(['enabled' => false]);
    }],
    'the bot was blocked before' => [function (Decision $decision) {
        $decision->search->user->markBotBlocked();
    }],
    'the bot is blocked' => [fn () => new FakeCardSender(new BotBlocked)],
]);

it('does not send a flat twice when the search is paused during the sending', function () {
    $listing = Listing::factory()->create(['status' => 'active', 'last_checked_at' => now()]);
    $listing->city->feeds()->create(['source' => $listing->source, 'params' => []]);
    $decision = Decision::factory()->for($listing)->for(Search::factory()->for($listing->city))->create();
    $sender = Mockery::mock(CardSender::class);
    $sender->shouldReceive('send')->once()->andReturnUsing(function (Decision $decision) {
        $decision->search->clearUnsentCatalogDecisions();

        return 1001;
    });
    app()->instance(CardSender::class, $sender);

    SendCard::dispatch($decision);

    // the buttons under the card lead to the same decision
    expect($decision->fresh())->sent_at->not->toBeNull()->telegram_message_id->toBe(1001);
});

it('waits as long as Telegram asks', function () {
    app()->instance(CardSender::class, new FakeCardSender(new TooManyMessages(retryAfter: 17)));
    $decision = Decision::factory()->create();

    $job = (new SendCard($decision))->withFakeQueueInteractions();
    app()->call($job->handle(...));

    $job->assertReleased(17);
    expect($decision->refresh()->sent_at)->toBeNull();
});

it('waits while Telegram is down', function (int $attempts, int $unanswered, int $seconds) {
    $decision = Decision::factory()->create();
    $job = (new SendCard($decision))->withFakeQueueInteractions();
    $job->job->attempts = $attempts;

    $job->handle(new FakeCardSender(new TelegramDown(unanswered: $unanswered)));

    $job->assertReleased($seconds);
    expect($decision->refresh()->sent_at)->toBeNull()
        ->and($job->retryUntil()->diffInHours(now(), absolute: true))->toEqualWithDelta(24, 0.1);
})->with([
    // It surely has not come: every few minutes
    'the first time' => [1, 0, 60],
    'the third' => [3, 0, 180],
    'after hours' => [40, 0, 300],
    // It may have come each time: twice as long as before, whatever else the job has waited for
    'no answer once' => [7, 1, 60],
    'four times' => [7, 4, 480],
    'nine times' => [40, 9, 3600],
]);

it('gives up a card that has gone without an answer too many times', function () {
    $job = (new SendCard(Decision::factory()->create()))->withFakeQueueInteractions();

    $job->handle(new FakeCardSender(new TelegramDown(unanswered: 10)));

    $job->assertFailed();
    $job->assertNotReleased();
});
