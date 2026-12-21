<?php

// Only what differs from vendor/nutgram/laravel/config/nutgram.php
return [
    'token' => env('TELEGRAM_TOKEN'),

    // The webhook address is public. Telegram sends a secret header with every
    // update, updates without it are ignored. The secret is md5(APP_KEY)
    'safe_mode' => true,

    'config' => [
        // For invite links, and so that the bot recognises /start@bot_name in groups
        'bot_name' => env('TELEGRAM_BOT_USERNAME') ?: null,
    ],
];
