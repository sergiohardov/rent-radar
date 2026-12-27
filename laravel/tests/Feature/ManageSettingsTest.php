<?php

use App\Ai\ModelSpending;
use App\Ai\OpenAiKey;
use App\Enums\DailyLimit;
use App\Filament\Pages\ManageSettings;
use App\Models\Admin;
use App\Models\Invite;
use App\Models\ModelCall;
use App\Models\Settings;
use App\Models\User;
use App\Telegram\BotAccount;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use SergiX44\Nutgram\Nutgram;

beforeEach(function () {
    $this->actingAs(Admin::factory()->create());
    config(['app.url' => 'https://rent.example.com']);
    Settings::current()->fill(['bot_token' => '111:old', 'bot_username' => 'old_bot', 'openai_key' => 'sk-old-1111'])->save();
});

/** Opens the window of a setting by the button next to it */
function openWindow(string $setting): Testable
{
    $button = ['bot_token' => 'editBot', 'openai_key' => 'editOpenAiKey', 'daily_limit' => 'edit_daily_limit', 'description_limit' => 'edit_description_limit', 'technical_email' => 'editEmail'][$setting];

    return Livewire::test(ManageSettings::class)->mountAction(TestAction::make($button)->schemaComponent($setting, schema: 'content'));
}

function typeSecret(string $setting, string $value): Testable
{
    return openWindow($setting)->fillForm(['secret' => $value]);
}

it('is closed without a login', function () {
    auth()->logout();

    $this->get('/admin/settings')->assertRedirect('/admin/login');
});

it('checks a new key and keeps it encrypted', function () {
    Http::fake(['api.openai.com/v1/models' => Http::response(['data' => []])]);

    typeSecret('openai_key', ' sk-new-2222 ')
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Збережено')
        // The key must not stay in the page
        ->assertSet('mountedActions', [])
        ->assertSee('••••2222')
        ->assertDontSee('sk-new');

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer sk-new-2222'));
    expect(app(OpenAiKey::class)->current())->toBe('sk-new-2222')
        ->and(DB::table('settings')->value('openai_key'))->not->toContain('sk-new')
        ->and(Settings::current()->toArray())->not->toHaveKey('openai_key');
});

it('replaces the saved key', function () {
    Http::fake(['api.openai.com/v1/models' => Http::response(['data' => []])]);
    Settings::current()->fill(['openai_key' => 'sk-old-3333'])->save();

    typeSecret('openai_key', 'sk-new-2222')->callMountedAction();

    expect(Settings::sole()->openai_key)->toBe('sk-new-2222');
});

it('keeps the working key when the new one is no good', function (string $key, int $status, string $error) {
    Http::fake(['api.openai.com/v1/models' => Http::response([], $status)]);

    $errors = typeSecret('openai_key', $key)->callMountedAction()->errors()->all();

    expect($errors)->toBe([$error])
        ->and(app(OpenAiKey::class)->current())->toBe('sk-old-1111');
})->with([
    'wrong' => ['sk-wrong', 401, 'OpenAI не приймає цей ключ. Перевірте, чи скопійовано його повністю.'],
    'OpenAI is down' => ['sk-new', 503, 'OpenAI не відповідає, нічого не збережено. Спробуйте ще раз за хвилину.'],
]);

it('takes a key that may not see the list of models', function () {
    Http::fake(['api.openai.com/v1/models' => Http::response([], 403)]);

    typeSecret('openai_key', 'sk-limited')->callMountedAction()->assertHasNoFormErrors();

    expect(app(OpenAiKey::class)->current())->toBe('sk-limited');
});

it('shows only the end of the key in use', function () {
    Settings::current()->fill(['openai_key' => 'sk-secret-4444'])->save();

    $this->get('/admin/settings')->assertOk()->assertSee('••••4444')->assertDontSee('sk-secret');
    openWindow('openai_key')->assertSet('mountedActions.0.data.secret', null)->assertDontSee('sk-secret');
});

it('shows the beginning of a key, which is no secret', function (array $saved, string $shown) {
    Settings::current()->fill($saved)->save();

    $this->get('/admin/settings')->assertSee($shown)->assertDontSee('SECRET');
})->with([
    'project key' => [['openai_key' => 'sk-proj-SECRET-4444'], 'sk-proj-••••4444'],
    'service key' => [['openai_key' => 'sk-svcacct-SECRET-4444'], 'sk-svcacct-••••4444'],
    'old key' => [['openai_key' => 'sk-SECRET-4444'], 'sk-••••4444'],
    'unknown kind' => [['openai_key' => 'SECRET-4444'], '••••4444'],
    'bot' => [['bot_token' => '8123456789:SECRET-4444'], '8123456789:••••4444'],
]);

it('checks a key without saving it', function () {
    Http::fake(['api.openai.com/v1/models' => Http::sequence()->push(['data' => []])->push([], 401)]);

    typeSecret('openai_key', 'sk-new-2222')
        ->callMountedAction(['check' => true])
        ->assertNotified('OpenAI приймає цей ключ')
        // The window stays open with the key in it, to press "save" next
        ->assertSet('mountedActions.0.data.secret', 'sk-new-2222')
        ->callMountedAction(['check' => true])
        ->assertHasFormErrors(['secret']);

    expect(app(OpenAiKey::class)->current())->toBe('sk-old-1111');
});

it('saves the key after the check', function () {
    Http::fake(['api.openai.com/v1/models' => Http::response(['data' => []])]);

    typeSecret('openai_key', 'sk-new-2222')->callMountedAction(['check' => true])->callMountedAction();

    expect(app(OpenAiKey::class)->current())->toBe('sk-new-2222');
});

it('asks for a key when the field is empty', function (string $setting) {
    openWindow($setting)->callMountedAction()->assertHasFormErrors(['secret' => 'required']);
})->with(['bot_token', 'openai_key']);

it('deletes the key', function () {
    openWindow('openai_key')
        ->callAction('delete')
        ->assertNotified('Видалено')
        ->assertSet('mountedActions', [])
        ->assertSee('Не підключено');

    expect(Settings::sole()->only('openai_key', 'bot_token'))->toBe(['openai_key' => null, 'bot_token' => '111:old']);
});

it('says when there is no bot and no key', function () {
    Settings::sole()->delete();

    $page = $this->get('/admin/settings')->assertSee('Без бота картки нікому не приходять')->getContent();
    // The address for letters is empty too, and all three can be added
    expect(substr_count($page, 'Не підключено'))->toBe(2)->and(substr_count($page, 'Додати'))->toBe(3);
    openWindow('openai_key')->assertActionHidden('delete');
    openWindow('bot_token')->assertActionHidden('delete');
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

    typeSecret('bot_token', '222:new_Token-1')
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertSet('mountedActions', [])
        ->assertSee('@new_bot')
        ->assertSee('••••en-1')
        ->assertDontSee('222:new');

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

it('checks a bot without changing it', function () {
    fakeTelegram();

    typeSecret('bot_token', '222:new')
        ->callMountedAction(['check' => true])
        ->assertNotified('Токен працює, це бот @new_bot')
        ->assertSet('mountedActions.0.data.secret', '222:new');

    expect(telegramCalls())->toBe(['222:new/getMe'])->and(app(BotAccount::class)->token())->toBe('111:old');
});

it('deletes the bot, even one that Telegram does not know any more', function (int $status) {
    fakeTelegram(['api.telegram.org/*/deleteWebhook' => Http::response([], $status)]);

    openWindow('bot_token')->callAction('delete')->assertNotified('Видалено')->assertSee('Без бота картки нікому не приходять');

    expect(telegramCalls())->toBe(['111:old/deleteWebhook'])
        ->and(Settings::sole()->only('bot_token', 'bot_username', 'openai_key'))
        ->toBe(['bot_token' => null, 'bot_username' => null, 'openai_key' => 'sk-old-1111']);
})->with(['working' => 200, 'unknown' => 401]);

it('deletes the bot when Telegram does not answer', function () {
    fakeTelegram(['api.telegram.org/*/deleteWebhook' => fn () => throw new ConnectionException('bot111:old')]);

    openWindow('bot_token')->callAction('delete')->assertNotified('Видалено');

    expect(app(BotAccount::class)->token())->toBeNull();
});

it('gives the bot from the panel to Nutgram', function () {
    Settings::current()->fill(['bot_token' => '222:new', 'bot_username' => 'new_bot'])->save();
    app()->forgetInstance(Nutgram::class);

    expect(app(Nutgram::class)->getConfig()->botName)->toBe('new_bot')
        ->and(config('nutgram.token'))->toBe('222:new');
});

it('does not disconnect a bot that only got a new token', function () {
    fakeTelegram();

    typeSecret('bot_token', '111:another')->callMountedAction();

    expect(telegramCalls())->toBe(['111:another/getMe', '111:another/setWebhook']);
});

it('leaves the webhook to the tunnel in development', function () {
    config(['app.url' => 'http://localhost:8080']);
    fakeTelegram();

    typeSecret('bot_token', '222:new')->callMountedAction()
        ->assertNotified();

    expect(telegramCalls())->toBe(['222:new/getMe', '111:old/deleteWebhook']);
});

it('connects the first bot, with no old one to disconnect', function () {
    Settings::sole()->delete();
    fakeTelegram();

    typeSecret('bot_token', '222:new')->callMountedAction()->assertSee('@new_bot');

    expect(telegramCalls())->toBe(['222:new/getMe', '222:new/setWebhook']);
});

it('keeps the working bot when the new one is no good', function (string $token, array $answers, string $error) {
    fakeTelegram($answers);

    $errors = typeSecret('bot_token', $token)->callMountedAction()->errors()->all();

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

    typeSecret('bot_token', '222:new')->callMountedAction()->assertHasNoFormErrors();

    expect(app(BotAccount::class)->username())->toBe('new_bot');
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

it('changes the daily limit and leaves the rest', function () {
    openWindow('daily_limit')
        ->assertSet('mountedActions.0.data.daily_limit', '0.50')
        ->fillForm(['daily_limit' => '1.29'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Збережено')
        ->assertSee('$1.29');

    expect(Settings::sole()->only('daily_limit_cents', 'bot_token', 'openai_key'))
        ->toBe(['daily_limit_cents' => 129, 'bot_token' => '111:old', 'openai_key' => 'sk-old-1111']);
});

it('changes the limit for descriptions apart from the one for listings', function () {
    openWindow('description_limit')
        ->assertSet('mountedActions.0.data.description_limit', '0.20')
        ->fillForm(['description_limit' => '0.35'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertSee('$0.35, витрачено');

    expect(Settings::sole()->only('daily_limit_cents', 'description_limit_cents'))->toBe(['daily_limit_cents' => 50, 'description_limit_cents' => 35]);
});

it('shows what each limit has left', function () {
    ModelCall::factory()->create(['cost' => 30_000]);
    ModelCall::factory()->create(['user_id' => User::factory(), 'cost' => 4_000]);

    $this->get('/admin/settings')
        ->assertSee('$0.50, витрачено $0.0300')
        ->assertSee('$0.20, витрачено $0.0040')
        ->assertSee('$0.0340 · 2 запити');
});

it('does not take a wrong limit', function (string $limit) {
    openWindow('daily_limit')->fillForm(['daily_limit' => $limit])->callMountedAction()->assertHasFormErrors(['daily_limit']);

    expect(Settings::sole()->daily_limit_cents)->toBe(50);
})->with(['', '-1', '101', 'багато']);

it('changes the address for technical letters', function (string $typed, ?string $saved, string $shown) {
    Settings::sole()->update(['technical_email' => 'old@example.com']);

    openWindow('technical_email')
        ->assertSet('mountedActions.0.data.technical_email', 'old@example.com')
        ->fillForm(['technical_email' => $typed])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Збережено')
        ->assertSee($shown);

    expect(Settings::sole()->technical_email)->toBe($saved);
})->with([
    'new' => [' tech@example.com ', 'tech@example.com', 'tech@example.com'],
    'empty again' => ['', null, 'Не вказано'],
]);

it('does not take a wrong address', function () {
    openWindow('technical_email')->fillForm(['technical_email' => 'tech@'])->callMountedAction()->assertHasFormErrors(['technical_email']);

    expect(Settings::sole()->technical_email)->toBeNull();
});

it('tells when the limit is reached or the model is off', function () {
    $this->get('/admin/settings')->assertDontSee('Вичерпано')->assertDontSee('Вимкнено');

    ModelCall::factory()->create(['cost' => 500_000]);
    $this->get('/admin/settings')->assertSee('Вичерпано');

    Settings::sole()->update(['daily_limit_cents' => 0]);
    $this->get('/admin/settings')->assertSee('Вимкнено')->assertDontSee('Вичерпано');
});

it('reads the settings row only once for the page and sees later changes', function () {
    DB::enableQueryLog();
    DB::flushQueryLog();

    $this->get('/admin/settings')->assertSee('@old_bot');

    $reads = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'select') && str_contains($query['query'], 'from `settings`'));
    DB::disableQueryLog();
    expect($reads)->toHaveCount(1);

    DB::table('settings')->where('id', 1)->update(['bot_username' => 'another_bot']);
    $this->get('/admin/settings')->assertSee('@another_bot')->assertDontSee('@old_bot');
});

it('aggregates the exact cost and both counts in one query', function () {
    // In Kyiv midnight was 22:00 UTC on the previous day.
    $this->travelTo('2026-12-23 22:30:00');
    ModelCall::factory()->create(['cost' => 51, 'created_at' => '2026-12-23 22:00:00']);
    ModelCall::factory()->create(['cost' => 20, 'failed' => true, 'created_at' => '2026-12-23 22:01:00']);
    ModelCall::factory()->create(['user_id' => User::factory(), 'cost' => 90, 'created_at' => '2026-12-23 22:02:00']);
    ModelCall::factory()->create(['cost' => 9_000_000, 'created_at' => '2026-12-23 21:59:59']);

    DB::enableQueryLog();
    DB::flushQueryLog();
    $spending = ModelSpending::todayWithin(DailyLimit::Listings);
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queryCount)->toBe(1)
        ->and($spending->usd)->toBe(71 / 1_000_000)
        ->and($spending->calls)->toBe(2)
        ->and($spending->failedCalls)->toBe(1)
        ->and(ModelSpending::todayWithin(DailyLimit::Descriptions)->usd)->toBe(90 / 1_000_000)
        ->and(ModelSpending::today()->usd)->toBe(161 / 1_000_000);
});
