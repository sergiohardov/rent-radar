<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cities', function (Blueprint $table) {
            // When there was an active search here: the city is read for some time after it
            $table->timestamp('last_searched_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cities', fn (Blueprint $table) => $table->dropColumn('last_searched_at'));
    }
};
