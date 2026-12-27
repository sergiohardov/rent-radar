<?php

use App\Models\Invite;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Testing\FakeNutgram;

/**
 * @param  array<string, mixed>  $from  the sender, as Telegram describes them
 */
function sendStart(array $from): FakeNutgram
{
    $code = Invite::factory()->create()->code;

    return app(Nutgram::class)
        ->hearMessage(['chat' => ['id' => 1, 'type' => 'private'], 'text' => "/start {$code}", 'from' => $from])
        ->reply();
}

it('remembers a new person and greets them', function () {
    // The id does not fit into 32 bits, real ones do not either
    sendStart(['id' => 7_123_456_789, 'first_name' => 'Олена', 'last_name' => 'Коваль', 'username' => 'olena_k'])
        ->assertReplyText(__('bot.start'));

    $user = User::sole();

    expect($user->telegram_id)->toBe(7_123_456_789)
        ->and($user->name)->toBe('Олена Коваль')
        ->and($user->username)->toBe('olena_k');
});

it('remembers a person without a last name and a username', function () {
    sendStart(['id' => 1, 'first_name' => 'Олена 🌻']);

    expect(User::sole())
        ->name->toBe('Олена 🌻')
        ->username->toBeNull();
});

it('recognises a person who comes back, even under a new name', function () {
    User::factory()->create(['telegram_id' => 1, 'name' => 'Олена', 'username' => 'olena_k']);

    sendStart(['id' => 1, 'first_name' => 'Лєна', 'last_name' => 'Коваль'])
        ->assertReplyText('З поверненням, Лєна!');

    expect(User::sole())
        ->name->toBe('Лєна Коваль')
        ->username->toBeNull();
});

it('does not mix up two people', function () {
    User::factory()->create(['telegram_id' => 1]);

    sendStart(['id' => 2, 'first_name' => 'Ігор'])->assertReplyText(__('bot.start'));

    expect(User::count())->toBe(2);
});

it('never keeps two rows for one person', function () {
    User::factory()->count(2)->create(['telegram_id' => 1]);
})->throws(UniqueConstraintViolationException::class);
