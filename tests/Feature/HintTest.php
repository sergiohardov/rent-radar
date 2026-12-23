<?php

use App\Models\Search;
use App\Models\User;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Testing\FakeNutgram;

/**
 * @param  array<string, mixed>  $message
 */
function sendAnything(array $message, ChatType $chat = ChatType::PRIVATE): FakeNutgram
{
    return app(Nutgram::class)->hearMessage([
        'from' => ['id' => 1, 'first_name' => 'Олена'],
        'chat' => ['id' => 1, 'type' => $chat->value],
        ...$message,
    ])->reply();
}

dataset('not understood', [
    'words' => [['text' => 'Привіт! Як справи?']],
    'an unknown command' => [['text' => '/help']],
    'a photo' => [['photo' => [['file_id' => 'a', 'file_unique_id' => 'b', 'width' => 1, 'height' => 1]]]],
    'a voice' => [['voice' => ['file_id' => 'a', 'file_unique_id' => 'b', 'duration' => 1]]],
]);

it('answers with a hint and the menu', function (array $message) {
    User::factory()->create(['telegram_id' => 1]);

    sendAnything($message)
        ->assertCalled('sendMessage')
        ->assertReplyText(__('bot.hint.create_search'))
        ->assertRaw(fn ($request) => $request->getRaw('reply_markup')['keyboard'][0][0]['text'] === 'Створити пошук');
})->with('not understood');

it('points to the search when there is one', function () {
    Search::factory()->for(User::factory()->state(['telegram_id' => 1]))->create();

    sendAnything(['text' => 'Привіт! Як справи?'])
        ->assertReplyText(__('bot.hint.my_search'))
        ->assertRaw(fn ($request) => $request->getRaw('reply_markup')['keyboard'][0][0]['text'] === 'Мій пошук');
});

it('tells a person outside that an invite is needed', function (array $message) {
    sendAnything($message)->assertCalled('sendMessage')->assertReplyText(__('bot.closed'));
})->with('not understood');

it('tells a blocked person only that the access is closed', function () {
    User::factory()->create(['telegram_id' => 1])->block();

    sendAnything(['text' => 'Привіт'])->assertCalled('sendMessage')->assertReplyText(__('bot.blocked'));
});

it('does not join the talk in a group', function () {
    User::factory()->create(['telegram_id' => 1]);

    sendAnything(['text' => 'Привіт'], ChatType::SUPERGROUP)->assertNoReply();
});
