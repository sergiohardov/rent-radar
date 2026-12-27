<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Of a residential complex, in the words of the site: a listing may name only the street
        Schema::table('places', fn (Blueprint $table) => $table->string('street')->nullable()->after('is_borough'));
    }

    public function down(): void
    {
        Schema::table('places', fn (Blueprint $table) => $table->dropColumn('street'));
    }
};
