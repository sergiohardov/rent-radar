<?php

use App\Filament\LoginCodes;
use App\Filament\Pages\AuthLogin;
use App\Mail\LoginCodeMail;
use App\Models\Admin;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
    // The email leaves after the response; in tests it leaves at once
    $this->withoutDefer();
    $this->admin = Admin::factory()->create(['email' => 'admin@example.com']);
});

function requestCode(string $email = 'admin@example.com'): Testable
{
    return Livewire::test(AuthLogin::class)->set('data.email', $email)->call('sendCode');
}

function codeFromEmail(): string
{
    return Mail::sent(LoginCodeMail::class)->last()->code;
}

function wrongCode(): string
{
    return codeFromEmail() === '00000000' ? '11111111' : '00000000';
}

it('sends guests of the admin panel to the login page', function () {
    $this->get('/admin')->assertRedirect('/admin/login');
    $this->get('/admin/login')->assertOk()->assertSee(__('admin.login.heading'));
});

it('lets an admin in with the code from the email', function () {
    $page = requestCode();

    Mail::assertSent(LoginCodeMail::class, 'admin@example.com');
    expect(codeFromEmail())->toMatch('/^\d{8}$/');

    $page->set('data.code', codeFromEmail())->call('logIn')
        ->assertHasNoErrors()
        ->assertRedirect('/admin');

    $this->assertAuthenticatedAs($this->admin);
    $this->get('/admin')->assertOk();
});

it('writes the code in the letter and how long it lives', function () {
    // The words themselves: a wrong key of a translation would be sent as it is
    (new LoginCodeMail('01234567'))
        ->assertHasSubject('Код для входу в '.config('app.name'))
        ->assertSeeInText('Ваш код: 01234567')
        ->assertSeeInText('Він діє 10 хвилин');
});

it('keeps an admin signed in after the session ends, if asked to', function () {
    requestCode()->set('data.code', codeFromEmail())->set('data.remember', true)->call('logIn');

    $name = auth()->guard()->getRecallerName();
    $cookie = Cookie::queued($name)->getValue();
    session()->flush();
    auth()->forgetGuards();

    $this->withCookie($name, $cookie)->get('/admin')->assertOk();
});

it('changes the form after the email and can go back', function () {
    requestCode()
        ->assertSeeHtml('wire:submit="logIn"')
        ->assertSee(__('admin.login.log_in'))
        ->assertDontSee(__('admin.login.send_code'))
        ->call('back')
        ->assertSeeHtml('wire:submit="sendCode"')
        ->assertSee(__('admin.login.send_code'))
        ->assertDontSee(__('admin.login.log_in'));
});

it('does not let in with a wrong code', function () {
    requestCode()->set('data.code', wrongCode())->call('logIn')->assertHasErrors('data.code');

    $this->assertGuest();
});

it('accepts a code only once', function () {
    requestCode();
    $codes = app(LoginCodes::class);

    expect($codes->check('admin@example.com', codeFromEmail()))->not->toBeNull()
        ->and($codes->check('admin@example.com', codeFromEmail()))->toBeNull();
});

it('only lets one attempt consume the code when two checks overlap', function () {
    $page = requestCode();
    $code = codeFromEmail();
    $key = "admin-login:code:{$this->admin->id}";
    $overlapped = false;
    $second = null;

    // Start the other check after the first one has read the hash, before it deletes it.
    Event::listen(CacheHit::class, function (CacheHit $event) use ($key, $code, &$overlapped, &$second): void {
        if ($event->key !== $key || $overlapped) {
            return;
        }

        $overlapped = true;
        $second = app(LoginCodes::class)->check('admin@example.com', $code);
    });

    $page->set('data.code', $code)->call('logIn')
        ->assertHasNoErrors()
        ->assertRedirect('/admin');

    expect($overlapped)->toBeTrue()
        ->and($second)->toBeNull();
    $this->assertAuthenticatedAs($this->admin);
});

it('does not accept an old code', function () {
    $page = requestCode();
    $this->travel(11)->minutes();

    $page->set('data.code', codeFromEmail())->call('logIn')->assertHasErrors('data.code');
});

it('burns the code after five wrong attempts', function () {
    $page = requestCode();
    foreach (range(1, 5) as $attempt) {
        $page->set('data.code', wrongCode())->call('logIn');
    }

    $page->set('data.code', codeFromEmail())->call('logIn')->assertHasErrors('data.code');

    $this->assertGuest();
});

it('does not reveal who is an admin', function () {
    $known = requestCode();
    $unknown = requestCode('stranger@example.com');

    Mail::assertSentCount(1);
    expect($unknown->instance()->getSubheading())
        ->toBe(str_replace('admin@', 'stranger@', $known->instance()->getSubheading()));

    $unknown->set('data.code', '12345678')->call('logIn')->assertHasErrors('data.code');
});

it('sends one code a minute to an address', function () {
    requestCode();
    // The database ignores letter case, so this is the same address
    requestCode('ADMIN@example.com')->assertHasErrors('data.email');
    Mail::assertSentCount(1);

    $this->travel(61)->seconds();
    requestCode()->assertHasNoErrors();
    Mail::assertSentCount(2);
});

it('sends ten codes a day to one who asks', function () {
    foreach (range(1, 10) as $time) {
        requestCode()->assertHasNoErrors();
        $this->travel(61)->seconds();
    }

    requestCode()->assertHasErrors('data.email');
    Mail::assertSentCount(10);
});

it('lets the admin in while a stranger asks for codes all day', function () {
    $codes = app(LoginCodes::class);
    $ask = function (string $ip) use ($codes): int {
        request()->server->set('REMOTE_ADDR', $ip);

        return $codes->send('admin@example.com');
    };
    foreach (range(1, 10) as $time) {
        expect($ask('203.0.113.1'))->toBe(0);
        $this->travel(61)->seconds();
    }

    // the stranger has no codes left, and that takes nothing from the admin
    expect($ask('203.0.113.1'))->toBeGreaterThan(60)
        ->and($ask('203.0.113.2'))->toBe(0);
});

it('limits requests from one IP whatever the address is', function () {
    foreach (range(1, 5) as $n) {
        requestCode("person{$n}@example.com")->assertHasNoErrors();
    }

    requestCode('person6@example.com')->assertHasErrors('data.email');
});

it('does not keep the code itself in the cache', function () {
    requestCode();

    expect(Cache::get("admin-login:code:{$this->admin->id}"))
        ->toBeString()
        ->not->toContain(codeFromEmail());
});
