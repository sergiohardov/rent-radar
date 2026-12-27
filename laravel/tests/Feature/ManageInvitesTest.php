<?php

use App\Filament\Resources\Invites\Pages\ListInvites;
use App\Models\Admin;
use App\Models\Invite;
use App\Models\Settings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\UniqueConstraintViolationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(Admin::factory()->create());
});

it('creates an invite with a random code and a link to copy', function () {
    Settings::current()->fill(['bot_username' => 'some_bot'])->save();
    $this->travelTo('2026-12-21 12:00:00');

    Livewire::test(ListInvites::class)
        ->callAction('create', ['note' => 'Друзі', 'max_uses' => 3])
        ->assertHasNoActionErrors();

    $invite = Invite::sole();
    expect($invite->note)->toBe('Друзі')
        ->and($invite->max_uses)->toBe(3)
        // Telegram allows only these characters in a link
        ->and($invite->code)->toMatch('/^[A-Za-z0-9]{12}$/')
        ->and($invite->link())->toBe("https://t.me/some_bot?start={$invite->code}");

    $this->get('/admin/invites')->assertOk()->assertSee($invite->code);
    $column = Livewire::test(ListInvites::class)->instance()->getTable()->getColumn('code')->record($invite);
    expect($column->getCopyableState($invite->code))->toBe($invite->link());
});

it('has no link to copy until there is a bot', function () {
    $invite = Invite::factory()->create();

    $column = Livewire::test(ListInvites::class)->instance()->getTable()->getColumn('code')->record($invite);

    expect($invite->link())->toBeNull()
        ->and($column->isCopyable($invite->code))->toBeFalse()
        ->and($column->getTooltip())->toBe('Спочатку підключіть бота в налаштуваннях');
});

it('lets one person in for 30 days by default', function () {
    // It is already the 22nd in Kyiv
    $this->travelTo('2026-12-21 22:30:00');

    Livewire::test(ListInvites::class)->callAction('create', ['note' => 'Друг']);

    // The end of 21 January in Kyiv, two hours ahead of UTC
    expect(Invite::sole())
        ->max_uses->toBe(1)
        ->expires_at->toDateTimeString()->toBe('2027-01-21 21:59:59');
});

it('can create an invite without an end date', function () {
    Livewire::test(ListInvites::class)->callAction('create', ['note' => 'Резюме', 'expires_at' => null]);

    expect(Invite::sole()->expires_at)->toBeNull();
});

it('does not accept wrong values', function (array $data, string $field, string $message) {
    $page = Livewire::test(ListInvites::class)
        ->callAction('create', ['note' => 'Друг', ...$data])
        ->assertHasActionErrors([$field]);

    expect($page->errors()->all())->toBe([$message])
        ->and(Invite::count())->toBe(0);
})->with([
    'no note' => [['note' => ''], 'note', 'Заповніть це поле.'],
    'nobody can enter' => [['max_uses' => 0], 'max_uses', 'Не менше ніж 1.'],
    'too many people' => [['max_uses' => 1001], 'max_uses', 'Не більше ніж 1000.'],
    'a date in the past' => [['expires_at' => '2020-01-01'], 'expires_at', 'Дата вже минула.'],
]);

it('revokes an invite', function () {
    $invite = Invite::factory()->create();
    $revoke = TestAction::make('revoke')->table($invite);

    Livewire::test(ListInvites::class)->callAction($revoke)->assertActionHidden($revoke);

    expect($invite->refresh()->revoked_at)->not->toBeNull();
});

it('never has two invites with one code', function () {
    Invite::factory()->create(['code' => 'same']);
    Invite::factory()->create(['code' => 'same']);
})->throws(UniqueConstraintViolationException::class);
