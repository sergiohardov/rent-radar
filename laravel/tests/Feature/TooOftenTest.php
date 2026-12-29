<?php

use App\Models\User;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatMemberStatus;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;

// One person cannot keep the bot busy: it warns once and then is silent until the time is over

beforeEach(function () {
    $this->freezeSecond();
    $this->times = function (int $count, Closure $what): void {
        for ($i = 0; $i < $count; $i++) {
            $what();
        }
    };
});

it('answers /start five times in ten minutes, with an invite or without', function () {
    ($this->times)(3, fn () => say('/start')->assertCalled('sendMessage', 2));
    ($this->times)(2, fn () => say('/start made-up-code')->assertReplyText(__('bot.invite_invalid')));

    say('/start')->assertCalled('sendMessage')->assertReplyText(__('bot.too_often', ['minutes' => 10]));
    say('/start')->assertNoReply();
    say('/start made-up-code')->assertNoReply();

    // another person is not to blame
    say('/start', telegramId: 2)->assertCalled('sendMessage', 2);

    $this->travel(601)->seconds();
    say('/start')->assertCalled('sendMessage', 2);
});

it('answers thirty other messages and buttons in a minute', function () {
    User::factory()->create(['telegram_id' => 1]);
    ($this->times)(15, fn () => say('Привіт')->assertReplyText(__('bot.hint.create_search')));
    ($this->times)(15, fn () => press('photos:1')->assertCalled('answerCallbackQuery'));

    press('photos:1')
        ->assertCalled('answerCallbackQuery')
        ->assertReply('answerCallbackQuery', ['text' => __('bot.too_often', ['minutes' => 1]), 'show_alert' => true]);
    say('Привіт')->assertNoReply();
    // it has a count of its own
    say('/start')->assertCalled('sendMessage');

    $this->travel(61)->seconds();
    say('Привіт')->assertReplyText(__('bot.hint.create_search'));
});

it('does not warn a group', function () {
    ($this->times)(7, fn () => say('/start', chat: ChatType::SUPERGROUP)->assertNoReply());
});

it('still learns that the person has blocked the bot', function () {
    $user = User::factory()->create(['telegram_id' => 1]);
    ($this->times)(32, fn () => say('Привіт'));

    app(Nutgram::class)->hearUpdateType(UpdateType::MY_CHAT_MEMBER, [
        'chat' => ['id' => 1, 'type' => 'private'],
        'from' => ['id' => 1, 'first_name' => 'Олена'],
        'new_chat_member' => ['status' => ChatMemberStatus::KICKED->value, 'user' => ['id' => 99]],
    ])->reply();

    expect($user->refresh()->bot_blocked_at)->not->toBeNull();
});
