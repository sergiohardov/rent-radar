<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('places', fn (Blueprint $table) => $table->string('neighbour_trust', 12)->default('full')->after('is_borough'));
    }

    public function down(): void
    {
        Schema::table('places', fn (Blueprint $table) => $table->dropColumn('neighbour_trust'));
    }
};
