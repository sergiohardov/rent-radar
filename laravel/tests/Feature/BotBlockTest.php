<?php

use App\Models\User;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatMemberStatus;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Testing\FakeNutgram;

function chatChanges(ChatMemberStatus $status, ChatType $chat = ChatType::PRIVATE): FakeNutgram
{
    return app(Nutgram::class)->hearUpdateType(UpdateType::MY_CHAT_MEMBER, [
        'chat' => ['id' => 1, 'type' => $chat->value],
        'from' => ['id' => 1, 'first_name' => 'Олена'],
        'new_chat_member' => ['status' => $status->value, 'user' => ['id' => 99]],
    ])->reply();
}

beforeEach(function () {
    $this->freezeSecond();
    $this->user = User::factory()->create(['telegram_id' => 1]);
});

it('remembers when a person blocks the bot and when they come back', function () {
    chatChanges(ChatMemberStatus::KICKED)->assertNoReply();

    expect($this->user->refresh()->bot_blocked_at->equalTo(now()))->toBeTrue()
        ->and($this->user->isReachable())->toBeFalse();

    chatChanges(ChatMemberStatus::MEMBER)->assertNoReply();

    expect($this->user->refresh()->bot_blocked_at)->toBeNull()
        ->and($this->user->isReachable())->toBeTrue();
});

it('is not confused by a group that removed the bot', function () {
    chatChanges(ChatMemberStatus::KICKED, ChatType::GROUP);

    expect($this->user->refresh()->isReachable())->toBeTrue();
});

it('says nothing to a person whose access is closed', function () {
    $this->user->block();

    chatChanges(ChatMemberStatus::KICKED)->assertNoReply();

    expect($this->user->refresh()->bot_blocked_at)->not->toBeNull();
});

it('ignores a stranger', function () {
    $this->user->delete();

    chatChanges(ChatMemberStatus::KICKED)->assertNoReply();

    expect(User::count())->toBe(0);
});

it('takes a message as a sign that the bot is not blocked', function () {
    $this->user->markBotBlocked();

    app(Nutgram::class)->hearMessage(['chat' => ['id' => 1, 'type' => 'private'], 'text' => '/start', 'from' => ['id' => 1, 'first_name' => 'Олена']])->reply();

    expect($this->user->refresh()->isReachable())->toBeTrue();
});
