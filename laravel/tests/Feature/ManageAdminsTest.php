<?php

use App\Filament\Resources\Admins\Pages\ListAdmins;
use App\Mail\LoginCodeMail;
use App\Models\Admin;
use App\Services\Auth\LoginCodes;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    $this->me = Admin::factory()->create(['email' => 'me@example.com']);
    $this->actingAs($this->me);
});

it('lists admins', function () {
    $this->get('/admin/admins')->assertOk()->assertSee('me@example.com');
});

it('adds an admin who can sign in right away', function () {
    Mail::fake();
    $this->withoutDefer();

    Livewire::test(ListAdmins::class)
        ->callAction('create', ['name' => 'Олена', 'email' => 'olena@example.com'])
        ->assertHasNoActionErrors();

    app(LoginCodes::class)->send('olena@example.com');
    Mail::assertSent(LoginCodeMail::class, 'olena@example.com');
});

it('does not add the same or a wrong email', function (string $email) {
    Livewire::test(ListAdmins::class)
        ->callAction('create', ['name' => 'Олена', 'email' => $email])
        ->assertHasActionErrors(['email']);

    expect(Admin::count())->toBe(1);
})->with(['me@example.com', 'ME@example.com', 'not-an-email', '']);

it('explains mistakes in Ukrainian', function () {
    $errors = Livewire::test(ListAdmins::class)
        ->callAction('create', ['name' => '', 'email' => 'me@example.com'])
        ->errors()->all();

    expect($errors)->toBe(['Заповніть це поле.', 'Таке значення вже є.']);
});

it('deletes another admin and signs them out', function () {
    $other = Admin::factory()->create();

    Livewire::test(ListAdmins::class)->callAction(TestAction::make('delete')->table($other));
    expect(Admin::pluck('id')->all())->toBe([$this->me->id]);

    // The browser of the deleted admin still has a session with their id
    auth()->forgetGuards();
    $this->withSession([auth()->guard()->getName() => $other->id])
        ->get('/admin')->assertRedirect('/admin/login');
});

it('does not let an admin delete themselves, even with a hand-made request', function () {
    $delete = fn (Admin $admin) => Livewire::test(ListAdmins::class)
        ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => (string) $admin->id])
        ->call('callMountedAction');

    $delete($this->me);
    expect($this->me->fresh())->not->toBeNull();

    // The same request works for another admin, so the check above is real
    $other = Admin::factory()->create();
    $delete($other);
    expect($other->fresh())->toBeNull();
});

it('hides the delete button from the admin themselves', function () {
    Livewire::test(ListAdmins::class)
        ->assertActionHidden(TestAction::make('delete')->table($this->me));
});
