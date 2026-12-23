<?php

use App\Models\Settings;

function moveKeysFromEnv(): void
{
    (require database_path('migrations/2026_12_23_210000_move_keys_from_env_to_settings.php'))->up();
}

beforeEach(function () {
    $this->env = $_SERVER;
});

afterEach(function () {
    $_SERVER = $this->env;
});

it('moves the bot and the key once, so that production does not stop', function () {
    $_SERVER = ['TELEGRAM_TOKEN' => '111:env', 'TELEGRAM_BOT_USERNAME' => 'env_bot', 'OPENAI_API_KEY' => 'sk-env'] + $_SERVER;

    moveKeysFromEnv();

    expect(Settings::sole()->only('bot_token', 'bot_username', 'openai_key'))
        ->toBe(['bot_token' => '111:env', 'bot_username' => 'env_bot', 'openai_key' => 'sk-env']);
});

it('does not touch what an admin has set', function () {
    Settings::current()->fill(['bot_token' => '222:panel'])->save();
    $_SERVER['TELEGRAM_TOKEN'] = '111:env';

    moveKeysFromEnv();

    expect(Settings::sole()->bot_token)->toBe('222:panel');
});

it('leaves a new installation empty', function () {
    moveKeysFromEnv();

    expect(Settings::count())->toBe(0);
});
