<?php

use App\Jobs\SendCard;
use App\Models\Decision;
use App\Telegram\CardSender;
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
    app()->instance(CardSender::class, $sender = new FakeCardSender(failures: 1));
    $decision = Decision::factory()->create();

    expect(fn () => SendCard::dispatch($decision))->toThrow(RuntimeException::class)
        ->and($decision->refresh()->sent_at)->toBeNull();

    SendCard::dispatch($decision);

    expect($sender->sent)->toHaveCount(1);
});
