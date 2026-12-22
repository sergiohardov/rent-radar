<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('decisions', function (Blueprint $table) {
            // When the person got the card. Empty: not sent yet, or decided before there were cards
            $table->timestamp('sent_at')->nullable()->after('euro_two_room');
            // The message in the person's chat
            $table->unsignedBigInteger('telegram_message_id')->nullable()->after('sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('decisions', function (Blueprint $table) {
            $table->dropColumn(['sent_at', 'telegram_message_id']);
        });
    }
};
