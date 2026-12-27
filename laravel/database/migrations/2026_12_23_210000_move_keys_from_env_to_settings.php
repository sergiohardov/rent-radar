<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The bot and the key of the model used to live in .env, now only an admin sets them in
 * the panel. This moves them once, so that a working bot does not stop after the update.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('settings')->exists()) {
            return;
        }

        // Then .env is not read, and the bot would silently stay without its token
        if (app()->configurationIsCached()) {
            throw new RuntimeException('Run "php artisan config:clear" and migrate again.');
        }

        $token = (string) Env::get('TELEGRAM_TOKEN');
        $key = (string) Env::get('OPENAI_API_KEY');
        if (blank($token) && blank($key)) {
            return;
        }

        DB::table('settings')->insert([
            'id' => 1,
            'bot_token' => filled($token) ? Crypt::encryptString($token) : null,
            'bot_username' => filled($token) ? Env::get('TELEGRAM_BOT_USERNAME') : null,
            'openai_key' => filled($key) ? Crypt::encryptString($key) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
