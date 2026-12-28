<?php

use App\Models\City;
use App\Models\Settings;
use SergiX44\Nutgram\Nutgram;

// What people see before they start: Telegram refuses texts that are too long

it('gives the bot its texts, its command and its logo', function () {
    Settings::current()->fill(['bot_token' => '1:token', 'bot_username' => 'radar_bot'])->save();
    cityWithFeed('Одеса');
    cityWithFeed('Київ');
    // The bot does not search here
    City::factory()->create(['name' => 'Львів']);
    $bot = telegramAnswers();

    $this->artisan('telegram:profile')->expectsOutput('@radar_bot has its profile. Cities: Київ, Одеса')->assertSuccessful();

    $calls = collect($bot->getRequestHistory())->mapWithKeys(fn (array $call) => [
        basename($call['request']->getUri()->getPath()) => (string) $call['request']->getBody(),
    ]);
    $text = fn (string $method, string $field) => json_decode($calls[$method], true)[$field];

    expect($calls->keys()->all())->toBe(['setMyShortDescription', 'setMyDescription', 'setMyCommands', 'setMyProfilePhoto'])
        ->and(mb_strlen($text('setMyShortDescription', 'short_description')))->toBeLessThanOrEqual(120)
        ->and($text('setMyDescription', 'description'))->toContain('Міста: Київ, Одеса.')
        // There is room for several cities more
        ->and(mb_strlen($text('setMyDescription', 'description')))->toBeLessThanOrEqual(480)
        ->and($calls['setMyCommands'])->toContain('start')
        // The picture itself, not only its name
        ->and(strlen($calls['setMyProfilePhoto']))->toBeGreaterThan(filesize(resource_path('images/bot-avatar.jpg')));
});

it('does not show the token when Telegram fails', function () {
    Settings::current()->fill(['bot_token' => '123456789:AAEhBOweik6ad9r_QXMENQjcrGbqCr4K-ab', 'bot_username' => 'radar_bot'])->save();
    app()->bind(Nutgram::class, fn () => throw new RuntimeException('cURL error 28 for https://api.telegram.org/bot123456789:AAEhBOweik6ad9r_QXMENQjcrGbqCr4K-ab/setMyDescription'));

    $this->artisan('telegram:profile')
        ->expectsOutputToContain('cURL error 28')
        ->doesntExpectOutputToContain('AAEhBOweik6ad9r')
        ->assertFailed();
});

it('needs a bot', function () {
    $this->artisan('telegram:profile')->expectsOutput('There is no bot yet, set it in the admin panel.')->assertFailed();
});
