<?php

use App\Filament\Resources\Users\ListUsers;
use App\Models\Admin;
use App\Models\ModelCall;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(Admin::factory()->create());
});

it('shows the list only to admins', function () {
    $this->get('/admin/users')->assertOk();

    auth()->logout();
    $this->get('/admin/users')->assertRedirect('/admin/login');
});

it('lists people, the newest first', function () {
    $old = User::factory()->create(['created_at' => now()->subDay()]);
    $new = User::factory()->create();

    Livewire::test(ListUsers::class)->assertCanSeeTableRecords([$new, $old], inOrder: true);
});

it('finds a person by name and username', function (string $search) {
    $olena = User::factory()->create(['name' => 'Олена Коваль', 'username' => 'olena_k']);
    $ihor = User::factory()->create(['name' => 'Ігор', 'username' => 'ihor']);

    Livewire::test(ListUsers::class)
        ->searchTable($search)
        ->assertCanSeeTableRecords([$olena])
        ->assertCanNotSeeTableRecords([$ihor]);
})->with(['Коваль', 'olena_k']);

it('shows only people without access', function () {
    $open = User::factory()->create();
    $blocked = User::factory()->create();
    $blocked->block();

    Livewire::test(ListUsers::class)
        ->filterTable('blocked')
        ->assertCanSeeTableRecords([$blocked])
        ->assertCanNotSeeTableRecords([$open]);
});

it('names the person before closing access', function () {
    $user = User::factory()->create(['name' => 'Олена Коваль']);

    $page = Livewire::test(ListUsers::class)->mountAction(TestAction::make('block')->table($user));

    expect($page->instance()->getMountedAction()->getModalHeading())->toBe('Закрити доступ: Олена Коваль');
});

it('closes and opens access', function () {
    $user = User::factory()->create();
    $block = TestAction::make('block')->table($user);
    $unblock = TestAction::make('unblock')->table($user);

    $page = Livewire::test(ListUsers::class)
        ->assertActionHidden($unblock)
        ->callAction($block);
    expect($user->refresh()->isBlocked())->toBeTrue();

    $page->assertActionHidden($block)->callAction($unblock);
    expect($user->refresh()->isBlocked())->toBeFalse();
});

it('shows time in Kyiv', function () {
    $user = User::factory()->create(['created_at' => '2026-12-21 22:30:00']);

    Livewire::test(ListUsers::class)
        ->assertTableColumnFormattedStateSet('created_at', '22.12.2026 00:30', $user);
});

it('shows how much the model has read for each person', function () {
    $olena = User::factory()->create();
    $ihor = User::factory()->create();
    ModelCall::factory(2)->create(['user_id' => $olena->id, 'cost' => 300]);
    ModelCall::factory()->create(['user_id' => $olena->id, 'cost' => 9_000, 'created_at' => now()->subDays(31)]);

    Livewire::test(ListUsers::class)
        ->assertTableColumnStateSet('readings', 2, $olena)
        ->assertTableColumnHasDescription('readings', '$0.0006', $olena)
        ->assertTableColumnStateSet('readings', 0, $ihor);
});
