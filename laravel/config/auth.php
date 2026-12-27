<?php

use App\Models\Admin;

// Only admins sign in with a browser, by a one-time code: see App\Services\Auth\LoginCodes.
// People who use the bot are recognised by Telegram and never sign in
return [
    'defaults' => [
        'guard' => 'web',
    ],

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'admins',
        ],
    ],

    'providers' => [
        'admins' => [
            'driver' => 'eloquent',
            'model' => Admin::class,
        ],
    ],
];
