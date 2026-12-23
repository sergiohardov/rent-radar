<?php

return [

    /*
    |--------------------------------------------------------------------------
    | The Model
    |--------------------------------------------------------------------------
    |
    | Which of the models below answers questions about listings.
    |
    */

    'model' => env('AI_MODEL', 'claude-haiku-5-5'),

    // Prices are in dollars per million tokens, checked on 2026-12-23:
    // https://platform.claude.com/docs/en/about-claude/pricing
    // https://developers.openai.com/api/docs/pricing
    'models' => [
        'claude-haiku-5-5' => ['provider' => 'anthropic', 'input_usd' => 0.10, 'output_usd' => 0.50],
        'gpt-6-luna' => ['provider' => 'openai', 'input_usd' => 0.10, 'output_usd' => 0.50],
        // Stronger ones, to see what the cheap ones miss
        'claude-sonnet-5-6' => ['provider' => 'anthropic', 'input_usd' => 2.00, 'output_usd' => 10.00],
        'gpt-6.2-sol' => ['provider' => 'openai', 'input_usd' => 2.00, 'output_usd' => 10.00],
    ],

    /*
    |--------------------------------------------------------------------------
    | Providers
    |--------------------------------------------------------------------------
    |
    | Read by laravel/ai. Only the providers of the models above are listed.
    |
    */

    'default' => 'anthropic',

    'providers' => [
        'anthropic' => [
            'driver' => 'anthropic',
            'key' => env('ANTHROPIC_API_KEY'),
            'url' => env('ANTHROPIC_URL', 'https://api.anthropic.com/v1'),
        ],

        'openai' => [
            'driver' => 'openai',
            'key' => env('OPENAI_API_KEY'),
            'url' => env('OPENAI_URL', 'https://api.openai.com/v1'),
            // OpenAI keeps the texts otherwise
            'store' => false,
        ],
    ],

];
