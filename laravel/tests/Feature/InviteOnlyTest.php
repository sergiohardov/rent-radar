<?php

use App\Contracts\ExchangeRates;
use App\Filament\Resources\Invites\Pages\ListInvites;
use App\Models\Admin;
use App\Models\Invite;
use App\Models\Listing;
use App\Models\User;
use Livewire\Livewire;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Fakes\FakeExchangeRates;

function start(int $telegramId, ?string $code = null, int $messages = 1): FakeNutgram
{
    return app(Nutgram::class)
        ->hearMessage(['chat' => ['id' => 1, 'type' => 'private'],
            'text' => trim("/start {$code}"),
            'from' => ['id' => $telegramId, 'first_name' => 'Олена'],
        ])
        ->reply()
        ->assertCalled('sendMessage', $messages);
}

it('lets a new person in with an invite and remembers which one', function () {
    $invite = Invite::factory()->create();

    start(1, $invite->code)->assertReplyText(__('bot.start'));

    expect(User::sole()->invite_id)->toBe($invite->id);
});

it('does not let in without an invite and keeps no data', function () {
    start(1, messages: 2)->assertReplyText(__('bot.closed'));

    expect(User::count())->toBe(0);
});

it('shows a person without an invite what a card looks like', function () {
    app()->instance(ExchangeRates::class, new FakeExchangeRates(usd: 45.0));

    start(1, messages: 2)->assertReply('sendMessage', [
        'parse_mode' => 'HTML',
        'text' => <<<'TEXT'
            Ось приклад картки. Квартира вигадана:

            💵 <b>350 $</b> (≈ 15 800 грн)
            🏠 2 кімнати · 7 поверх з 16
            📍 вул. Генуезька · Аркадія

            ✅ Можна з котом: «Можна з тваринами»
            ❓ Посудомийна машина: не вказано

            ❓ Площа: не вказано

            ⚠️ Зверніть увагу на строк: «Здається до 15 травня»

            DIM.RIA
            TEXT,
    ], 1);

    // the flat is invented and stays out of the base
    expect(Listing::count())->toBe(0);
});

it('does not let in with an invite that no longer works', function (Closure $makeCode) {
    start(1, $makeCode())->assertReplyText(__('bot.invite_invalid'));

    expect(User::firstWhere('telegram_id', 1))->toBeNull();
})->with([
    'unknown' => [fn () => 'nosuchcode12'],
    'revoked' => [fn () => tap(Invite::factory()->create(), fn ($invite) => $invite->revoke())->code],
    'expired' => [fn () => Invite::factory()->create(['expires_at' => now()->subSecond()])->code],
    'used up' => [fn () => Invite::factory()->has(User::factory())->create(['max_uses' => 1])->code],
]);

it('lets in as many people as the invite allows', function () {
    $invite = Invite::factory()->create(['max_uses' => 2, 'expires_at' => null]);

    start(1, $invite->code)->assertReplyText(__('bot.start'));
    start(2, $invite->code)->assertReplyText(__('bot.start'));
    start(3, $invite->code)->assertReplyText(__('bot.invite_invalid'));

    expect(User::pluck('telegram_id')->all())->toBe([1, 2]);
});

it('does not ask people inside for an invite and does not spend one on them', function () {
    User::factory()->create(['telegram_id' => 1]);
    $invite = Invite::factory()->create();

    start(1)->assertReplyText('З поверненням, Олена!');
    start(1, $invite->code)->assertReplyText('З поверненням, Олена!');

    expect($invite->users()->count())->toBe(0);
});

it('keeps people inside after their invite is revoked', function () {
    $invite = Invite::factory()->create();
    start(1, $invite->code);
    $invite->revoke();

    start(1)->assertReplyText('З поверненням, Олена!');
});

it('shows admins how many people used an invite', function () {
    $this->actingAs(Admin::factory()->create());
    $invite = Invite::factory()->has(User::factory()->count(2))->create(['max_uses' => 5]);

    Livewire::test(ListInvites::class)->assertTableColumnStateSet('used', '2 / 5', $invite);
});
