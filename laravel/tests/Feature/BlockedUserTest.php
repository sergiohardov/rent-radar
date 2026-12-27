<?php

use App\Models\User;
use SergiX44\Nutgram\Nutgram;

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1, 'name' => 'Олена']);
    $this->message = ['chat' => ['id' => 1, 'type' => 'private'], 'text' => '/start', 'from' => ['id' => 1, 'first_name' => 'Лєна']];
});

it('tells a blocked person that the access is closed and does nothing else', function () {
    $this->user->block();

    app(Nutgram::class)->hearMessage($this->message)->reply()
        ->assertCalled('sendMessage')
        ->assertReplyText(__('bot.blocked'));

    expect($this->user->refresh()->name)->toBe('Олена');
});

it('answers again when the access is open', function () {
    $this->user->block();
    $this->user->unblock();

    app(Nutgram::class)->hearMessage($this->message)->reply()
        ->assertReplyText('З поверненням, Лєна!');
});

it('does not touch other people', function () {
    $this->user->block();
    User::factory()->create(['telegram_id' => 2]);

    app(Nutgram::class)->hearMessage(['chat' => ['id' => 1, 'type' => 'private'], 'text' => '/start', 'from' => ['id' => 2, 'first_name' => 'Ігор']])->reply()
        ->assertReplyText('З поверненням, Ігор!');
});

it('protects every command, also the ones added later', function () {
    $this->user->block();
    $bot = app(Nutgram::class);
    $bot->onCommand('later', fn (Nutgram $bot) => $bot->sendMessage('secret'));

    $bot->hearMessage(['chat' => ['id' => 1, 'type' => 'private'], 'text' => '/later', 'from' => ['id' => 1, 'first_name' => 'Лєна']])->reply()
        ->assertCalled('sendMessage')
        ->assertReplyText(__('bot.blocked'));
});
