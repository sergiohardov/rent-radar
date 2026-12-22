<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('searches', function (Blueprint $table) {
            // Whose search it is and who gets the cards
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });

        // Until now there was only the sample search of the seeder: it goes to the first person in the bot
        $first = DB::table('users')->min('id');
        $first === null ? DB::table('searches')->delete() : DB::table('searches')->update(['user_id' => $first]);

        Schema::table('searches', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('searches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
