<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Empty: the text was not read. An empty list: it was, and names no place
        Schema::table('listings', fn (Blueprint $table) => $table->json('text_places')->nullable()->after('complex'));
    }

    public function down(): void
    {
        Schema::table('listings', fn (Blueprint $table) => $table->dropColumn('text_places'));
    }
};
