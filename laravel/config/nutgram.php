<?php

// Only what differs from vendor/nutgram/laravel/config/nutgram.php
return [
    // The bot is set in the admin panel, see App\Telegram\BotAccount. Without this line the
    // package would look for a token in .env
    'token' => null,

    // The webhook address is public. Telegram sends a secret header with every
    // update, updates without it are ignored. The secret is md5(APP_KEY)
    'safe_mode' => true,
];
