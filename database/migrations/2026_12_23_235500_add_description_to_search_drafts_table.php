<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('search_drafts', function (Blueprint $table) {
            // How the model has understood the text. It is paid for, so it is kept until the text changes
            $table->json('description')->nullable()->after('text');
            // Empty until the person names one city where the bot can search
            $table->foreignId('city_id')->nullable()->after('description')->constrained();
        });
    }

    public function down(): void
    {
        Schema::table('search_drafts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('city_id');
            $table->dropColumn('description');
        });
    }
};
