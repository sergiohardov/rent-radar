<?php

use App\Filament\ManageSettings;
use App\Models\Admin;
use App\Models\Invite;
use App\Models\ModelCall;
use App\Models\Settings;
use App\Questions\OpenAiKey;
use App\Telegram\BotAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use SergiX44\Nutgram\Nutgram;

beforeEach(function () {
    $this->actingAs(Admin::factory()->create());
    config(['app.url' => 'https://rent.example.com']);
    Settings::current()->fill(['bot_token' => '111:old', 'bot_username' => 'old_bot', 'openai_key' => 'sk-old-1111'])->save();
});

it('is closed without a login', function () {
    auth()->logout();

    $this->get('/admin/settings')->assertRedirect('/admin/login');
});

it('checks a new key and keeps it encrypted', function () {
    Http::fake(['api.openai.com/v1/models' => Http::response(['data' => []])]);

    Livewire::test(ManageSettings::class)
        ->fillForm(['openai_key' => ' sk-new-2222 '])
        ->call('save')
        ->assertHasNoFormErrors()
        // The key must not stay in the page
        ->assertSet('data.openai_key', null)
        ->assertSee('«2222»');

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer sk-new-2222'));
    expect(app(OpenAiKey::class)->current())->toBe('sk-new-2222')
        ->and(DB::table('settings')->value('openai_key'))->not->toContain('sk-new')
        ->and(Settings::current()->toArray())->not->toHaveKey('openai_key');
});

it('replaces the saved key', function () {
    Http::fake(['api.openai.com/v1/models' => Http::response(['data' => []])]);
    Settings::current()->fill(['openai_key' => 'sk-old-3333'])->save();

    Livewire::test(ManageSettings::class)->fillForm(['openai_key' => 'sk-new-2222'])->call('save');

    expect(Settings::sole()->openai_key)->toBe('sk-new-2222');
});

it('keeps the working key when the new one is no good', function (string $key, int $status, string $error) {
    Http::fake(['api.openai.com/v1/models' => Http::response([], $status)]);

    $errors = Livewire::test(ManageSettings::class)->fillForm(['openai_key' => $key])->call('save')->errors()->all();

    expect($errors)->toBe([$error])
        ->and(app(OpenAiKey::class)->current())->toBe('sk-old-1111');
})->with([
    'wrong' => ['sk-wrong', 401, 'OpenAI не приймає цей ключ. Перевірте, чи скопійовано його повністю.'],
    'OpenAI is down' => ['sk-new', 503, 'OpenAI не відповідає, нічого не збережено. Спробуйте ще раз за хвилину.'],
]);

it('takes a key that may not see the list of models', function () {
    Http::fake(['api.openai.com/v1/models' => Http::response([], 403)]);

    Livewire::test(ManageSettings::class)->fillForm(['openai_key' => 'sk-limited'])->call('save')->assertHasNoFormErrors();

    expect(app(OpenAiKey::class)->current())->toBe('sk-limited');
});

it('shows only the end of the key in use', function () {
    Settings::current()->fill(['openai_key' => 'sk-secret-4444'])->save();

    $this->get('/admin/settings')->assertOk()->assertSee('«4444»')->assertDontSee('sk-secret');
});

it('says when there is no bot and no key', function () {
    Settings::sole()->delete();

    $this->get('/admin/settings')->assertSee('Ключа немає')->assertSee('Бота ще не підключено');
});

/** @param  array<string, mixed>  $answers  by the method of Telegram, "ok" for the rest */
function fakeTelegram(array $answers = []): void
{
    Http::fake($answers + [
        'api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['username' => 'new_bot']]),
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
    ]);
}

/** @return list<string> "111:old/deleteWebhook" */
function telegramCalls(): array
{
    return Http::recorded()->map(fn (array $pair) => str_replace('https://api.telegram.org/bot', '', $pair[0]->url()))->values()->all();
}

it('changes the bot and moves the messages to it', function () {
    fakeTelegram();

    Livewire::test(ManageSettings::class)
        ->fillForm(['bot_token' => '222:new_Token-1'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertSet('data.bot_token', null)
        ->assertSee('@new_bot');

    expect(telegramCalls())->toBe(['222:new_Token-1/getMe', '222:new_Token-1/setWebhook', '111:old/deleteWebhook'])
        ->and(app(BotAccount::class)->token())->toBe('222:new_Token-1')
        ->and(DB::table('settings')->value('bot_token'))->not->toContain('new_Token')
        ->and(Invite::factory()->create()->link())->toStartWith('https://t.me/new_bot?start=')
        // The key of the model is left as it was
        ->and(app(OpenAiKey::class)->current())->toBe('sk-old-1111');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/setWebhook')
        && $request['url'] === 'https://rent.example.com/telegram/webhook'
        && $request['secret_token'] === md5(config('app.key')));
});

it('gives the bot from the panel to Nutgram', function () {
    Settings::current()->fill(['bot_token' => '222:new', 'bot_username' => 'new_bot'])->save();
    app()->forgetInstance(Nutgram::class);

    expect(app(Nutgram::class)->getConfig()->botName)->toBe('new_bot')
        ->and(config('nutgram.token'))->toBe('222:new');
});

it('does not disconnect a bot that only got a new token', function () {
    fakeTelegram();

    Livewire::test(ManageSettings::class)->fillForm(['bot_token' => '111:another'])->call('save');

    expect(telegramCalls())->toBe(['111:another/getMe', '111:another/setWebhook']);
});

it('leaves the webhook to the tunnel in development', function () {
    config(['app.url' => 'http://localhost:8080']);
    fakeTelegram();

    Livewire::test(ManageSettings::class)->fillForm(['bot_token' => '222:new'])->call('save')
        ->assertNotified();

    expect(telegramCalls())->toBe(['222:new/getMe', '111:old/deleteWebhook']);
});

it('connects the first bot, with no old one to disconnect', function () {
    Settings::sole()->delete();
    fakeTelegram();

    Livewire::test(ManageSettings::class)->fillForm(['bot_token' => '222:new'])->call('save')->assertSee('@new_bot');

    expect(telegramCalls())->toBe(['222:new/getMe', '222:new/setWebhook']);
});

it('keeps the working bot when the new one is no good', function (string $token, array $answers, string $error) {
    fakeTelegram($answers);

    $errors = Livewire::test(ManageSettings::class)->fillForm(['bot_token' => $token])->call('save')->errors()->all();

    expect($errors)->toBe([$error])
        ->and(app(BotAccount::class)->token())->toBe('111:old')
        ->and(app(BotAccount::class)->username())->toBe('old_bot')
        ->and(implode(' ', telegramCalls()))->not->toContain('deleteWebhook');
})->with([
    'unknown to Telegram' => ['222:wrong', fn () => ['api.telegram.org/*/getMe' => Http::response(['ok' => false], 401)], 'Telegram не знає такого токена. Перевірте, чи скопійовано його повністю.'],
    'not a token' => ['222:a/../../x', fn () => [], 'Telegram не знає такого токена. Перевірте, чи скопійовано його повністю.'],
    'Telegram is down' => ['222:new', fn () => ['api.telegram.org/*/getMe' => fn () => throw new ConnectionException('bot222:new')], 'Telegram не відповідає, нічого не збережено. Спробуйте ще раз за хвилину.'],
    'not connected' => ['222:new', fn () => ['api.telegram.org/*/setWebhook' => Http::response(['ok' => false], 400)], 'Telegram не підключив бота, працює попередній. Спробуйте ще раз за хвилину.'],
]);

it('changes the bot even when the old one is gone', function () {
    fakeTelegram(['api.telegram.org/*/deleteWebhook' => fn () => throw new ConnectionException('gone')]);

    Livewire::test(ManageSettings::class)->fillForm(['bot_token' => '222:new'])->call('save')->assertHasNoFormErrors();

    expect(app(BotAccount::class)->username())->toBe('new_bot');
});

it('saves neither when one of the two is wrong', function () {
    fakeTelegram(['api.openai.com/*' => Http::response([], 401)]);

    Livewire::test(ManageSettings::class)
        ->fillForm(['bot_token' => '222:new', 'openai_key' => 'sk-wrong'])
        ->call('save')
        ->assertHasFormErrors(['openai_key']);

    expect(app(BotAccount::class)->token())->toBe('111:old')->and(telegramCalls()[0])->toBe('222:new/getMe');
});

it('changes nothing when the fields are empty', function () {
    Livewire::test(ManageSettings::class)->call('save')->assertHasNoFormErrors()->assertNotified('Нічого не змінено');

    expect(app(BotAccount::class)->token())->toBe('111:old')->and(app(OpenAiKey::class)->current())->toBe('sk-old-1111');
});

it('shows what the model has cost today and in 30 days, by Kyiv time', function () {
    // In Kyiv it is 00:30 on the 24th
    $this->travelTo('2026-12-23 22:30:00');
    ModelCall::factory()->create(['cost' => 71, 'created_at' => '2026-12-23 22:10:00']);
    ModelCall::factory()->create(['cost' => 0, 'failed' => true, 'created_at' => '2026-12-23 22:05:00']);
    ModelCall::factory()->create(['cost' => 1_500_000, 'created_at' => '2026-12-23 21:50:00']);
    ModelCall::factory()->create(['cost' => 9_000_000, 'created_at' => '2026-11-24 21:59:59']);

    $this->get('/admin/settings')
        ->assertSee('$0.0001 · 2 запити · без відповіді: 1')
        ->assertSee('$1.50 · 3 запити · без відповіді: 1');
});

it('shows zero before the first call', function () {
    $this->get('/admin/settings')->assertSee('$0.0000 · 0 запитів');
});

it('changes the daily limit and leaves the bot and the key', function () {
    Livewire::test(ManageSettings::class)
        ->assertSet('data.daily_limit', '0.50')
        ->fillForm(['daily_limit' => '1.29'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Збережено')
        ->assertSet('data.daily_limit', '1.29');

    expect(Settings::sole()->only('daily_limit_cents', 'bot_token', 'openai_key'))
        ->toBe(['daily_limit_cents' => 129, 'bot_token' => '111:old', 'openai_key' => 'sk-old-1111']);
});

it('does not take a wrong limit', function (string $limit) {
    Livewire::test(ManageSettings::class)->fillForm(['daily_limit' => $limit])->call('save')->assertHasFormErrors(['daily_limit']);

    expect(Settings::sole()->daily_limit_cents)->toBe(50);
})->with(['', '-1', '101', 'багато']);

it('changes the address for technical letters', function (string $typed, ?string $saved) {
    Settings::sole()->update(['technical_email' => 'old@example.com']);

    Livewire::test(ManageSettings::class)
        ->assertSet('data.technical_email', 'old@example.com')
        ->fillForm(['technical_email' => $typed])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Збережено');

    expect(Settings::sole()->technical_email)->toBe($saved);
})->with([
    'new' => [' tech@example.com ', 'tech@example.com'],
    'empty again' => ['', null],
]);

it('does not take a wrong address', function () {
    Livewire::test(ManageSettings::class)->fillForm(['technical_email' => 'tech@'])->call('save')->assertHasFormErrors(['technical_email']);

    expect(Settings::sole()->technical_email)->toBeNull();
});

it('tells when the limit is reached', function () {
    $this->get('/admin/settings')->assertDontSee('Межу на сьогодні вичерпано');

    ModelCall::factory()->create(['cost' => 500_000]);

    $this->get('/admin/settings')->assertSee('Межу на сьогодні вичерпано');
});
