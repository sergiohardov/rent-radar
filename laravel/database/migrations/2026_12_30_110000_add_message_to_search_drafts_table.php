<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('search_drafts', function (Blueprint $table) {
            $table->unsignedBigInteger('telegram_message_id')->nullable()->after('city_id');
        });
    }

    public function down(): void
    {
        Schema::table('search_drafts', fn (Blueprint $table) => $table->dropColumn('telegram_message_id'));
    }
};
