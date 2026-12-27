<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('searches', function (Blueprint $table) {
            // What to do with a euro two-room flat, one of App\Matching\EuroTwoRoomChoice
            $table->string('euro_two_room', 10)->default('flag')->after('rooms_max');
        });

        Schema::table('decisions', function (Blueprint $table) {
            // The flat looks like a euro two-room one, the person has to be told
            $table->boolean('euro_two_room')->default(false)->after('unknown');
        });
    }

    public function down(): void
    {
        Schema::table('searches', function (Blueprint $table) {
            $table->dropColumn('euro_two_room');
        });

        Schema::table('decisions', function (Blueprint $table) {
            $table->dropColumn('euro_two_room');
        });
    }
};
