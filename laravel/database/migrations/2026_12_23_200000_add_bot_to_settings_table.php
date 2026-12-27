<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            // Encrypted with APP_KEY. Both are empty: the bot from .env is used
            $table->text('bot_token')->nullable()->after('id');
            // Telegram tells it by the token, invite links need it
            $table->string('bot_username')->nullable()->after('bot_token');
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn(['bot_token', 'bot_username']);
        });
    }
};
