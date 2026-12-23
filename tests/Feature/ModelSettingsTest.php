<?php

use App\Filament\ModelSettings;
use App\Models\Admin;
use App\Models\Settings;
use App\Questions\OpenAiKey;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(Admin::factory()->create());
    config(['ai.providers.openai.key' => 'sk-from-env-1111']);
});

it('is closed without a login', function () {
    auth()->logout();

    $this->get('/admin/model')->assertRedirect('/admin/login');
});

it('checks a new key and keeps it encrypted', function () {
    Http::fake(['api.openai.com/v1/models' => Http::response(['data' => []])]);

    Livewire::test(ModelSettings::class)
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

    Livewire::test(ModelSettings::class)->fillForm(['openai_key' => 'sk-new-2222'])->call('save');

    expect(Settings::sole()->openai_key)->toBe('sk-new-2222');
});

it('keeps the working key when the new one is no good', function (string $key, int $status, string $error) {
    Http::fake(['api.openai.com/v1/models' => Http::response([], $status)]);

    $errors = Livewire::test(ModelSettings::class)->fillForm(['openai_key' => $key])->call('save')->errors()->all();

    expect($errors)->toBe([$error])
        ->and(app(OpenAiKey::class)->current())->toBe('sk-from-env-1111');
})->with([
    'wrong' => ['sk-wrong', 401, 'OpenAI не приймає цей ключ. Перевірте, чи скопійовано його повністю.'],
    'OpenAI is down' => ['sk-new', 503, 'OpenAI не відповідає, ключ не збережено. Спробуйте ще раз за хвилину.'],
    'empty' => ['', 200, 'Заповніть це поле.'],
]);

it('takes a key that may not see the list of models', function () {
    Http::fake(['api.openai.com/v1/models' => Http::response([], 403)]);

    Livewire::test(ModelSettings::class)->fillForm(['openai_key' => 'sk-limited'])->call('save')->assertHasNoFormErrors();

    expect(app(OpenAiKey::class)->current())->toBe('sk-limited');
});

it('shows only the end of the key in use', function () {
    Settings::current()->fill(['openai_key' => 'sk-secret-4444'])->save();

    $this->get('/admin/model')->assertOk()->assertSee('«4444»')->assertDontSee('sk-secret');
});

it('says when there is no key', function () {
    config(['ai.providers.openai.key' => null]);

    $this->get('/admin/model')->assertSee('Ключа немає');
});
