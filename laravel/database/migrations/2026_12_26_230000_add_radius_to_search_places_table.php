<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('search_places', function (Blueprint $table) {
            // In metres. Empty: only the place itself
            $table->unsignedSmallInteger('radius')->nullable()->after('within');
            // Of a point or a block between streets, they are not in the directory
            $table->json('shape')->nullable()->after('radius');
        });
    }

    public function down(): void
    {
        Schema::table('search_places', fn (Blueprint $table) => $table->dropColumn(['radius', 'shape']));
    }
};
